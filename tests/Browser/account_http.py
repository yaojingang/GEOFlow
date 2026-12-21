"""Direct HTTP client for the project/task and personal/lead parity fixtures."""

import base64
import json
import secrets
from pathlib import Path

import requests


class AccountHttp:
    def __init__(self, base):
        self.base = base + "/api/v1/management/account/"
        self.sessions = {}

    def call(self, args, stdin, reject):
        args = list(map(str, args))
        profile = args[args.index("--profile") + 1]
        if args[1] == "login":
            session = requests.Session()
            session.trust_env = False
            response = session.post(
                self.base + "sessions",
                json={
                    "permission_set": args[args.index("--permission-set") + 1],
                    "username": args[args.index("--username") + 1],
                    "password": stdin.rstrip("\n"),
                },
                timeout=30,
            )
            assert response.status_code == 200
            session.headers["Authorization"] = "Bearer " + response.json()["data"]["token"]
            self.sessions[profile] = session
            return ""
        session = self.sessions[profile]
        if args[1] == "account":
            assert args[2] == "whoami"
            args = [*args[:2], "identity"]
        action = args[2]
        fields = dict(zip(args[3::2], args[4::2]))
        params = {"project_id": int(fields["--project"])} if "--project" in fields else {}
        rid = fields.get("--request-id", secrets.token_hex(12))

        def request(path, body=None):
            response = session.request(
                "GET" if body is None else "POST",
                self.base + path,
                json=body,
                params=params if body is None else {},
                headers={"X-Client-Request-Id": rid},
                timeout=45,
            )
            if reject:
                assert response.status_code in (401, 403, 404, 422), (action, path, response.status_code)
                return {"state": "unverified", "status": response.status_code}
            assert response.status_code == 200, (action, path, response.status_code)
            return response.json()["data"]

        if action in ("identity", "list", "projects", "receipt"):
            result = request(
                {"identity": "session", "list": "tasks", "projects": "projects", "receipt": "receipts/" + rid}[action]
            )
        elif action == "logout":
            result = request("logout", {})
            assert result["revoked"]
        elif action in ("review", "enqueue"):
            path = "tasks/" + fields["--task"] + "/"
            if action == "review":
                result = request(path + "access-review", dict(params, action="tasks.enqueue"))
            else:
                result = request(path + "enqueue", dict(params, plan=fields["--plan"]))
        else:
            payload = json.loads(Path(fields["--input"]).read_text())
            if action == "export":
                cursor = 0
                chunks = []
                count = 0
                while cursor is not None:
                    result = request(
                        "actions", {"mode": "read", "action": "leads.export", "input": dict(payload, after_id=cursor)}
                    )
                    if reject:
                        break
                    count += result["count"]
                    chunks.append(base64.b64decode(result["csv_base64"], validate=True))
                    assert result["next_id"] is None or result["next_id"] > cursor
                    cursor = result["next_id"]
                if not reject:
                    dest = Path(fields["--output"])
                    dest.touch(mode=0o600, exist_ok=False)
                    dest.write_bytes(b"".join(chunks))
                    result = {"count": count}
            else:
                body = {
                    "mode": {"query": "read", "plan": "preview", "commit": "apply"}[action],
                    "action": fields["--operation"],
                    "input": payload,
                }
                if action == "commit":
                    body["plan"] = fields["--plan"]
                result = request("actions", body)
        return json.dumps(result)

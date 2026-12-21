"""Check the shipped account adapter against a minimal CLI protocol fixture."""

import json
from pathlib import Path
import sys
import unittest
from types import SimpleNamespace
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "scripts"))
import account_task


class AccountContractTest(unittest.TestCase):
    def run_helper(self, action, responses, operation=None, **options):
        args = SimpleNamespace(action=action, operation=operation, input="private.json", cli=sys.executable,
                               profile="selected", request_id="request-123", plan="opaque", **options)
        commands = []

        def invoke(argv, **options):
            self.assertEqual(argv[1], "account")
            self.assertEqual(argv[-3:], ["--profile", "selected", "--no-interaction"])
            commands.append(argv[2:-3])
            return SimpleNamespace(returncode=0, stdout=json.dumps(responses[len(commands)-1]))

        with patch.object(account_task.subprocess, "run", side_effect=invoke):
            return account_task.run(args), commands

    def test_live_catalog_and_target_description(self):
        contract = {"account_contract": account_task.CONTRACT}
        for action, op, response in [
            ("catalog", None, {"operations": {"projects.get": "read"}}),
            ("describe", "projects.get", {"mode": "read", "target_check_required": True}),
        ]:
            data, commands = self.run_helper(action, [contract, contract, response], op)
            self.assertEqual(data, response)
            self.assertEqual(commands[-1], [action, op] if op else [action])
        with self.assertRaisesRegex(account_task.Stopped, "operation_unavailable"):
            self.run_helper("describe", [contract, contract], "content.tokens.create")

    def test_digest_change_stops_before_invocation(self):
        with self.assertRaisesRegex(account_task.Stopped, "cli_digest_mismatch"):
            self.run_helper("identity", [], cli_sha256="0" * 64)
        with patch.object(account_task, "digest", side_effect=[b"a", b"b"]):
            with self.assertRaisesRegex(account_task.Stopped, "cli_changed"):
                self.run_helper("identity", [])

    def test_governance_passes_only_private_paths_and_refuses_inline_secrets(self):
        contract = {"account_contract": account_task.CONTRACT}
        op = "content.tokens.create"
        session = dict(contract, catalog={op: "preview_required"})
        paths = dict(credentials_file="owner-only.json", output="new-token")
        result = {"operation": op, "client_request_id": "request-123", "state": "succeeded", "result": {"secret_file": paths["output"]}}
        data, commands = self.run_helper("commit", [contract, session, result], op, **paths)
        self.assertEqual(data, result)
        self.assertEqual(commands[-1][4:8], ["--output", "new-token", "--credentials-file", "owner-only.json"])
        with self.assertRaises(account_task.Stopped):
            self.run_helper("commit", [contract, session, {"result": {"one_time_secret": "blocked"}}], op, **paths)

    def test_identity_and_logout_use_the_bound_session(self):
        contract = {"account_contract": account_task.CONTRACT}
        session = dict(contract, admin={"id": 123})
        identity, commands = self.run_helper("identity", [contract, session])
        self.assertEqual(identity, session)
        self.assertEqual(commands, [["info"], ["whoami"]])
        result, commands = self.run_helper("logout", [contract, session, {"revoked": True}])
        self.assertTrue(result["revoked"])
        self.assertEqual(commands[-1], ["logout"])

    def test_stale_core_and_missing_or_read_only_capability_block_writes(self):
        contract = {"account_contract": account_task.CONTRACT}
        for session in [{"account_contract": "old"}, contract, dict(contract, catalog={"leads.update": "read"})]:
            with self.assertRaises(account_task.Stopped):
                self.run_helper("plan", [contract, session], "leads.update")

    def test_content_discovery_is_scoped_and_partial_results_survive_receipt_checks(self):
        contract = {"account_contract": account_task.CONTRACT}
        op = "content.topics.batch.publish"
        inputs = {"target": [], "form": True}
        session = dict(contract, catalog={op: "preview_required"}, content_inputs={op: inputs})
        self.assertEqual(self.run_helper("describe", [contract, session], op)[0], inputs)
        with self.assertRaises(account_task.Stopped):
            self.run_helper("describe", [contract, session], "content.articles.list")
        receipt = {"operation": op, "client_request_id": "request-123", "state": "failed",
                   "result": {"failed_count": 1}}
        self.assertEqual(self.run_helper("commit", [contract, session, receipt], op)[0], receipt)
        with self.assertRaises(account_task.Stopped):
            self.run_helper("commit", [contract, session, dict(receipt, client_request_id="wrong")], op)

    def test_commit_verifies_the_operation_and_request_id(self):
        contract = {"account_contract": account_task.CONTRACT}
        for op in ["optimization.apply", "optimization.rollback", "lead-forms.delete", "account.password.update"]:
            session = dict(contract, catalog={op: "preview_required"})
            receipt = {"operation": op, "state": "succeeded", "client_request_id": "request-123"}
            _, commands = self.run_helper("commit", [contract, session, receipt], op)
            self.assertEqual(commands[-1], ["manage", op, "--input", "private.json", "--plan", "opaque",
                                            "--client-request-id", "request-123"])
            for change in [dict(client_request_id="other"), dict(operation="other"), dict(state="failed")]:
                with self.assertRaises(account_task.Stopped):
                    self.run_helper("commit", [contract, session, dict(receipt, **change)], op)

    def test_workbench_keeps_running_receipts_and_rejects_plaintext_secrets(self):
        contract = {"account_contract": account_task.CONTRACT}
        op = "content.workspace.messages.create"
        session = dict(contract, catalog={op: "preview_required"})
        receipt = {"operation": op, "state": "running", "client_request_id": "request-123"}
        data, commands = self.run_helper("commit", [contract, session, receipt], op)
        self.assertEqual(data, receipt)
        self.assertIn("--timeout", commands[-1])
        op = "content.workspace.protected-actions.execute"
        session["catalog"][op] = "preview_required"
        with self.assertRaisesRegex(account_task.Stopped, "unexpected_secret_response"):
            self.run_helper("commit", [contract, session, dict(receipt, operation=op, state="succeeded",
                            result={"one_time_secret": "fixture"})], op)

    def test_theme_packages_keep_handles_on_the_server(self):
        contract = {"account_contract": account_task.CONTRACT}
        for op in ("content.theme-packages.imports.create", "content.theme-packages.exports.create"):
            session = dict(contract, catalog={op: "preview_required"})
            receipt = {"operation": op, "client_request_id": "request-123", "state": "succeeded",
                       "result": {"package_handle": "fixture"}}
            with self.assertRaisesRegex(account_task.Stopped, "unexpected_secret_response"):
                self.run_helper("commit", [contract, session, receipt], op)

    def test_distribution_rejects_inline_files_and_credentials(self):
        contract = {"account_contract": account_task.CONTRACT}
        for op, key in [("content.channels.package.download", "one_time_file"),
                        ("content.channels.secret.reveal", "one_time_secret"),
                        ("content.link-pool.imports.errors", "one_time_file")]:
            session = dict(contract, catalog={op: "preview_required"})
            receipt = {"operation": op, "client_request_id": "request-123", "state": "succeeded",
                       "result": {key: "fixture"}}
            with self.assertRaisesRegex(account_task.Stopped, "unexpected_secret_response"):
                self.run_helper("commit", [contract, session, receipt], op)

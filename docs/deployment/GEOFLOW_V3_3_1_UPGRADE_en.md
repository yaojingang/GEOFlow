# GEOFlow 3.3.1 upgrade guide

[简体中文](GEOFLOW_V3_3_1_UPGRADE.md) | English

GEOFlow 3.3.1 is a security and stability update recommended for every site. Version `3.3.0` was not published separately, and its changes are included here. Upgrading from 3.2.1 applies 11 new migrations, and upgrading from 3.3.0 source applies 5. Both need a maintenance window.

## Choose a path

| Current deployment | Action |
|---|---|
| New installation | Verify the source ZIP and initialize an empty database with the [production deployment guide](DEPLOYMENT.md) |
| Standard Docker 3.2.1, or deployed from 3.3.0 source | Follow the manual maintenance upgrade below |
| 3.2.1 managed by the Updater | Wait for the paired signed update. The Updater 0.5.0 Compose file lacks the services added in this release, so do not apply the manual steps to a managed instance |
| Earlier versions | Check Redis persistence and backups with the [3.2.1 upgrade guide](GEOFLOW_V3_2_1_UPGRADE_en.md) first, then test the migration and recovery in a separate environment |

## Before upgrading

1. Back up PostgreSQL, the complete Redis `/data` directory, `storage/`, custom themes, `.env.prod`, the previous images, and the Compose files. Keep the existing `APP_KEY`. Restore a copy in a separate environment and confirm that you can sign in.
2. Check `.env.prod`. The 3.2.1 example already contains the three settings below, but older environment files may not. Without them, live updates for tasks and the AI Workspace stop working and no page reports it.

   ```dotenv
   REVERB_BROADCAST_HOST=reverb
   REVERB_BROADCAST_PORT=18080
   REVERB_BROADCAST_SCHEME=http
   ```

3. Check the database password and the Reverb secret. If the site still uses `DB_PASSWORD` or `REVERB_APP_SECRET` from the example file, [replace them](#replace-example-credentials).
4. Choose the generation concurrency for the server's memory. `generation-queue` runs 2 replicas by default, each using about 90 MB with a 384 MB limit. On small servers, set `GEOFLOW_TASK_GENERATION_CONCURRENCY=1` in `.env.prod`.

## Manual maintenance upgrade for standard Docker

Leave the old deployment directory unchanged. Extract 3.3.1 into a new directory and copy the existing `.env.prod` and Compose override files into it. Use absolute paths for `POSTGRES_DATA_DIR` and `REDIS_DATA_DIR`, because relative paths in the new directory may point to an empty database. `storage/` is mounted by relative path, so copy it into the new directory after stopping the site. Otherwise uploaded images and files will be missing.

1. In the **old deployment directory**, enter maintenance mode, stop the web entrance and background services, and stop the application once in-flight requests and jobs have finished.

   ```bash
   GEOFLOW_COMPOSE_PROJECT=existing-instance-project
   dc() { docker compose --env-file .env.prod -f docker-compose.prod.yml -p "$GEOFLOW_COMPOSE_PROJECT" "$@"; }
   dc exec app php artisan down
   dc stop $(dc config --services | grep -vxE 'postgres|redis|init|app')
   dc stop app
   ```

2. Copy the complete `storage/` from the old directory into the **new deployment directory**, keeping file permissions. In the new directory, define the same `GEOFLOW_COMPOSE_PROJECT` and `dc`, build the images, and inspect the plan. If `.env.prod` sets `GEOFLOW_APP_IMAGE` or `GEOFLOW_WEB_IMAGE`, change them to the new image names. The official 3.2.1 source sequence is `4`. Check the number of pending migrations and note `plan_sha256`.

   ```bash
   dc config --quiet
   dc build app web
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     app php artisan geoflow:upgrade --phase=inspect --source-sequence=4 --json
   ```

3. Once everything is drained and backed up, apply the migrations and backfills, then verify them.

   ```bash
   GEOFLOW_OPERATION=upgrade-331-maintenance-001
   GEOFLOW_PLAN_SHA256=PLAN_SHA256_FROM_INSPECT
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     -e GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=false \
     -e GEOFLOW_SECURITY_UPGRADE_DRAIN_CONFIRMED=true \
     app php artisan geoflow:upgrade --phase=apply --strategy=maintenance \
     --source-sequence=4 --operation="$GEOFLOW_OPERATION" \
     --plan-sha256="$GEOFLOW_PLAN_SHA256" --json
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     app php artisan geoflow:upgrade --phase=verify --strategy=maintenance \
     --source-sequence=4 --operation="$GEOFLOW_OPERATION" \
     --plan-sha256="$GEOFLOW_PLAN_SHA256" --json
   ```

   If the run stops at `security_audit`, see why with `dc run --rm --no-deps -e AUTO_OPTIMIZE=false app php artisan geoflow:security-audit`. Sites that set `GEOFLOW_OUTBOUND_PRIVATE_TARGETS`, for example to reach a model on the internal network, always stop here. Confirm that each exception is still needed, clear the setting while the site is stopped, rerun both commands with the same operation ID, and restore the value once they pass. If the run stops at `retrieval_backfill`, handle `tasks_deferred` as described in [section 3.1 of the deployment guide (Chinese)](DEPLOYMENT.md#31-受管图片删除升级门禁).

4. When both commands return `"status":"pass"`, start the new version. `generation-queue` is a new service. The site runs without it, but then generates only one article at a time.

   ```bash
   dc up -d --wait ai-quality-deadlines-queue
   dc up -d --remove-orphans app web queue ai-quality-queue ai-quality-backfill-queue \
     ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
   dc exec app php artisan up
   ```

## After upgrading

1. Check `/up`, the homepage, admin login, articles, uploads, knowledge bases, and the task list. Start one task and confirm that it generates an article.
2. Run the deployment configuration check and handle each finding: `dc run --rm app php artisan geoflow:security-audit --config`
3. **Download the package again for every target site and redeploy it.** Upgrading the server does not update code already deployed on target sites, and old packages lack the security fixes in this release.
4. Review city sync tasks created earlier by staff accounts, and confirm their content and target cities.
5. Articles refused under the old rules are not re-evaluated automatically and need a new inspection. Only super administrators can release them directly.
6. Choose a different model for AI inspection than for writing, so that one model is less likely to repeat its own mistakes.

## Replace example credentials

Do this inside the maintenance window with the application stopped. Change the database first, then `DB_PASSWORD` in `.env.prod`. Both values must match.

```bash
dc exec postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
```

Enter `\password` in the session and follow the prompts, which keeps the password out of the command history. After changing `REVERB_APP_SECRET`, recreate `app`, `reverb`, and every queue service.

## Roll back

- If the upgrade fails, keep the maintenance state and logs. Restore the old code and images, the original `APP_KEY`, and a database, Redis, storage, and configuration backup from the same point in time. Verify the result before switching back.
- If the new version has already accepted writes, back up the new data first and plan the reconciliation.
- If the target version has no `generation-queue`, handle the jobs left in that queue first, as described in [section 7 of the deployment guide (Chinese)](DEPLOYMENT.md#7-回滚与更新).

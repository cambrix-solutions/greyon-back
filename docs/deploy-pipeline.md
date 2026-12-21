# Deploy pipeline — GHCR image → Coolify

Build the Laravel engine image in **GitHub Actions** (from `nixpacks.toml`), push to GHCR, then ask Coolify to pull and restart. The small prod box no longer runs Nixpacks builds.

```
push to main
  → ci.yml            PHPUnit only (no deploy)
  → docker-image.yml  nixpacks → GHCR (:latest + short SHA) → Coolify deploy API
```

Runtime secrets (DB, `APP_KEY`, MAIL, GOOGLE, …) stay in Coolify and are injected at container start. Nothing secret is baked into the image. `start.sh` (from `nixpacks.toml`) still runs at **container start**: storage dirs, optional `RUN_MIGRATIONS`, `SeedAssetsSeeder`, `chown`, `storage:link`, `config:cache`, `storage:cors-map`, then nginx + php-fpm + queue workers via supervisord.

Image: `ghcr.io/cambrix-solutions/greyon-back`  
Workdir layout: `/app` (persistent volume mounts under `/app/storage/app/public`).

---

## One-time setup (Max)

### 1. GitHub Actions secrets (reuse existing)

This repo already has:

| Secret | Role |
|--------|------|
| `COOLIFY_DEPLOY_WEBHOOK` | Full deploy URL, e.g. `https://coolify.ictcenter.blog/api/v1/deploy?uuid=<ENGINE_UUID>` |
| `COOLIFY_API_TOKEN` | Coolify → Keys & Tokens → Bearer token |

`docker-image.yml` POSTs the webhook with `Authorization: Bearer ${COOLIFY_API_TOKEN}`. No new `COOLIFY_URL` / `COOLIFY_TOKEN` / `COOLIFY_ENGINE_UUID` secrets are required.

If deploy returns **401**, refresh `COOLIFY_API_TOKEN` in Coolify and update the GitHub secret (this was why `ci.yml` failed on every push to `main`).

### 2. Make the GHCR package public

The git repo is public; the server should pull without `docker login`.

1. After the first successful workflow run creates the package  
2. GitHub → **cambrix-solutions** → Packages → `greyon-back`  
3. Package settings → **Change visibility** → **Public**

(No registry login on the Coolify host.)

### 3. Switch the Coolify app to Docker Image

In Coolify (`https://coolify.ictcenter.blog`) → engine application:

| Setting | Value |
|---------|--------|
| Build Pack | **Docker Image** (not Nixpacks) |
| Image | `ghcr.io/cambrix-solutions/greyon-back:latest` |
| Ports Exposes | **80** |
| Domains | keep existing (`engine.greyon.site`, …) |
| Environment variables | keep existing (DB, `APP_KEY`, MAIL, GOOGLE, `FRONTEND_URL`, …) — build **and** runtime as today; they are not in the image |
| Persistent storage | mount at `/app/storage/app/public` (same volume as today) |
| Post-deployment | `php artisan migrate --force --no-interaction` (prefer this over `RUN_MIGRATIONS`) |
| Health check | `/up` |

### 4. Disable Coolify auto-deploy on git push

Turn **off** Coolify “Auto Deploy” / watch on the GitHub repo for this app. Deploys are triggered by Actions after the image is pushed (`COOLIFY_DEPLOY_WEBHOOK`), so a git push must not start a Nixpacks build on the server.

### 5. Smoke-check

1. Merge to `main` (or run **Docker image** → workflow_dispatch).  
2. Confirm Actions pushed `:latest` and the short SHA.  
3. Confirm Coolify redeployed and `https://engine.greyon.site/up` returns 200.  
4. Confirm uploads/seed assets still resolve under `/storage/...`.

---

## Local image smoke test

```bash
# Same Dockerfile Coolify got from nixpacks.toml (build.sh is the reference)
nixpacks build . --name greyon-back:local --out .
bash .nixpacks/build.sh   # or: sudo docker build -f .nixpacks/Dockerfile …

APP_KEY=$(php -r "echo 'base64:'.base64_encode(random_bytes(32));")
sudo docker run --rm -d --name greyon-back-smoke -p 8080:80 \
  -e PORT=80 \
  -e APP_KEY="$APP_KEY" \
  -e APP_ENV=production \
  -e APP_DEBUG=false \
  -e APP_URL=http://127.0.0.1:8080 \
  -e LOG_CHANNEL=stderr \
  -e DB_CONNECTION=sqlite \
  -e DB_DATABASE=/tmp/smoke.sqlite \
  -e SESSION_DRIVER=file \
  -e CACHE_STORE=file \
  -e QUEUE_CONNECTION=sync \
  -e RUN_MIGRATIONS=false \
  greyon-back:local

# wait for nginx/php-fpm/supervisord
sleep 15
curl -fsS -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8080/up
sudo docker stop greyon-back-smoke
```

---

## Related

- Runtime / env / volume detail: `docs/COOLIFY.md`
- Nixpacks definition (nginx, php-fpm, supervisor, `start.sh`): `nixpacks.toml`
- Workflows: `.github/workflows/ci.yml`, `.github/workflows/docker-image.yml`

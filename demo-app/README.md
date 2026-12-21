# DeployFlow Demo App

A tiny zero-dependency app used to prove a DeployFlow installation end-to-end
(staging smoke, docs screenshots, first-run walkthroughs). It is not part of
the DeployFlow codebase — it lives here as a copyable starting point; the
canonical demo repository is `fairulmuhammad/deployflow-demo`.

## Run it standalone

```bash
docker build -t deployflow-demo .
docker run -p 8080:8080 deployflow-demo
curl localhost:8080/         # hello page
curl localhost:8080/healthz  # ok
BROKEN=1 docker run -e BROKEN=1 -p 8080:8080 deployflow-demo
curl localhost:8080/healthz  # 500 (broken variant)
```

## Deploy it with DeployFlow

1. In DeployFlow, create an application bound to this repository.
2. Build configuration: `dockerfile_path: Dockerfile`, `context: .`,
   `container_port: 8080`, health check path `/healthz`, port `8080`.
3. Create an environment (branch `main`) and deploy. The deployment should
   go green: pull → deploy → health_check → activate.
4. Broken variant: add an environment variable `BROKEN=1` (DeployFlow env
   vars), deploy again. Expected: `HEALTH_CHECK_FAILED`, no traffic switch,
   previous release still active. Remove `BROKEN` and deploy to recover, or
   use Rollback.
5. Duplicate-webhook check: re-deliver a push webhook twice; only one
   deployment may result.

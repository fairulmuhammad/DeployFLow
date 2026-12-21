# syntax=docker/dockerfile:1

# DeployFlow build worker (DF-018).
#
# Build context: this directory (`workers/build-worker`).
#   docker build -t deployflow/build-worker:dev workers/build-worker
#
# The worker talks to a *rootless* BuildKit daemon through BUILDKIT_HOST.
# It never mounts docker.sock, never runs privileged, and never builds on the
# control-plane host (AGENTS.md I-1, WORKER-CONTRACTS §12).

# buildctl client copied from the official rootless BuildKit image.
FROM moby/buildkit:v0.17.1-rootless AS buildkit

FROM node:22-alpine AS runtime

RUN apk add --no-cache \
        ca-certificates \
        git \
        tini \
    && addgroup -S -g 10001 worker \
    && adduser -S -D -H -u 10001 -G worker worker \
    && mkdir -p /app /var/lib/deployflow/workspaces /home/worker \
    && chown -R 10001:10001 /var/lib/deployflow /home/worker

COPY --from=buildkit /usr/bin/buildctl /usr/bin/buildctl

WORKDIR /app

COPY --chown=10001:10001 package.json ./
COPY --chown=10001:10001 src ./src

ENV NODE_ENV=production \
    WORKSPACE_ROOT=/var/lib/deployflow/workspaces \
    BUILDKIT_HOST=unix:///run/buildkit/buildkitd.sock \
    WORKER_MAX_CONCURRENCY=1 \
    HEARTBEAT_INTERVAL_MS=30000 \
    LEASE_SECONDS=90 \
    REQUEST_TIMEOUT_MS=15000

USER 10001:10001

# Ephemeral per-job workspaces. Mount a volume here so builds do not fill the
# container writable layer; workspaces are deleted in a finally block.
VOLUME ["/var/lib/deployflow/workspaces"]

ENTRYPOINT ["tini", "--", "node", "src/cli.js"]

# syntax=docker/dockerfile:1

# DeployFlow deployment agent (DF-023).
#
# Build context: this directory (`workers/deployment-agent`).
#   docker build -t deployflow/deployment-agent:dev workers/deployment-agent
#
# This is the ONLY DeployFlow service allowed to talk to a Docker daemon
# (docs/DEPLOYMENT.md §6, WORKER-CONTRACTS §13). The docker CLI is copied
# from the official docker:27-cli image; no BuildKit and no git are needed.
#
# The container deliberately runs as ROOT: it must open the host Docker
# socket bind-mounted at /run/docker.sock, whose group id varies per host.
# Running as a fixed non-root uid would break on most hosts, and adding the
# agent to the socket group dynamically is not portable. The socket IS the
# trust boundary for this service (DEPLOYMENT §6): compromise of the agent
# container is treated as compromise of the Docker host, so the agent gets
# no other host mounts, publishes no ports, and only ever creates/stops/
# removes containers and networks labelled deployflow.managed=true.

# Digest-pinned docker CLI (27.5.1-cli index, resolved via
# `docker buildx imagetools inspect docker:27-cli`); bump deliberately.
FROM docker:27-cli@sha256:851f91d241214e7c6db86513b270d58776379aacc5eb9c4a87e5b47115e3065c AS dockercli

FROM node:22-alpine AS runtime

RUN apk add --no-cache \
        ca-certificates \
        tini \
    && mkdir -p /app /run/deployflow-env

COPY --from=dockercli /usr/local/bin/docker /usr/local/bin/docker

WORKDIR /app

COPY package.json ./
COPY src ./src

ENV NODE_ENV=production \
    DOCKER_HOST=unix:///run/docker.sock \
    DEPLOY_ENV_DIR=/run/deployflow-env \
    WORKER_MAX_CONCURRENCY=1 \
    HEARTBEAT_INTERVAL_MS=30000 \
    REQUEST_TIMEOUT_MS=15000

# Root on purpose (see header): socket access. Do not add a USER directive.

ENTRYPOINT ["tini", "--", "node", "src/cli.js"]

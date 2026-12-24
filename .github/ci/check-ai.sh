#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# End-to-end check of the local text AI (compose profile "ai", the default model):
# start the stack with Ollama, download the model, and write one test scenario
# draft with "php artisan iron-table:ai-check".

set -euo pipefail
cd "$(dirname "$0")/../.."

[ -f .env ] || ./scripts/setup.sh
sed -i -e 's|^AI_ENABLED=.*|AI_ENABLED=true|' -e 's|^AI_PROVIDER=.*|AI_PROVIDER=ollama|' \
    -e 's|^AI_IMAGE_PROVIDER=.*|AI_IMAGE_PROVIDER=|' -e 's|^COMPOSE_PROFILES=.*|COMPOSE_PROFILES=ai|' .env
docker compose up -d --wait --wait-timeout 300

model="$(grep '^AI_MODEL=' .env | cut -d= -f2-)"
model="${model:-qwen2.5:1.5b}"
echo "== Download $model"
docker compose exec -T ollama ollama pull "$model"

echo "== Write a test draft"
docker compose exec -T app php artisan iron-table:ai-check

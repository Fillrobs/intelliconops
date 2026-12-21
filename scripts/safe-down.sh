#!/bin/bash
# Safe shutdown script — creates a backup before taking Docker down
# Usage: ./scripts/safe-down.sh

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
COMPOSE=(docker compose -f "$PROJECT_DIR/compose.dev.yaml")

echo "=== IntelliconOps Safe Shutdown ==="
echo ""

# 1. Create a tagged backup
echo "[1/3] Creating pre-shutdown database backup..."
cd "$PROJECT_DIR"
"${COMPOSE[@]}" exec -T app php artisan intelliconops:backup create 2>&1 || {
    echo "WARNING: Backup failed, but continuing with shutdown..."
}

# 2. Export definitions
echo "[2/3] Exporting definitions..."
"${COMPOSE[@]}" exec -T app php artisan export:definitions --pretty 2>&1 || {
    echo "WARNING: Export failed, but continuing with shutdown..."
}

# 3. Down WITHOUT -v (preserves volumes)
echo "[3/3] Stopping containers (volumes preserved)..."
"${COMPOSE[@]}" down 2>&1

echo ""
echo "✅ Safe shutdown complete."
echo "   Volumes preserved. Backups stored in app/storage/app/backups/"
echo "   To restart: python3 scripts/dev_up.py"

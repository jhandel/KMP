#!/usr/bin/env bash
# Apply every migration stream in TenantMigrationPlan order to the default connection.
set -euo pipefail
exec "$(dirname "$0")/cake" updateDatabase "$@"

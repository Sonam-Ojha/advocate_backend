# LegalWorkspace — backend

Laravel 13 REST API (PHP 8.4, MySQL 8, Redis, Sanctum, Reverb).
Setup, run and test instructions: see the [root README](../README.md).
Architecture: [docs/ARCHITECTURE.md](../docs/ARCHITECTURE.md).

| Endpoint | Description |
| --- | --- |
| `GET /api/v1/health` | Database, cache and Redis checks (`503` when degraded) |
| `GET /api/v1/config` | Public branding, locales, auth options, feature flags |
| `GET /up` | Liveness probe |
# advocate_backend

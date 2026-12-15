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

## Cloud session quick start (development only)

On a Linux machine with Docker but without PHP 8.4, Redis or MySQL (for example a Claude Code cloud session):

```bash
./scripts/cloud-start.sh              # API on http://localhost:8000 (SQLite, OTP code shown on screen)
./scripts/cloud-start.sh --with-app   # also the Expo web preview of ../advocate_app on http://localhost:8081
```

The script writes a local `.env` from `.env.example` (never committed), migrates, and creates a
test advocate (Mobile OTP, `9876543210`). To start the app's preview by hand instead: in
`advocate_app`, run `cp .env.example .env && npm ci && npx expo start --web --port 8081`.

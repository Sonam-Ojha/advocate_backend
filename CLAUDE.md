# Backend (Laravel 13 API)

Project-wide guidance lives in the repository root: `../CLAUDE.md`.
Architecture: `../docs/ARCHITECTURE.md` · Database: `../docs/DATABASE.md`.

Quick reference (PHP 8.4 required):

- Run: `php artisan dev` (serve + queue + Reverb on 6001 + scheduler)
- Test: `php artisan test` (in-memory SQLite; MySQL is production, MySQL tests pending)
- Style: `vendor/bin/pint`
- Endpoints: `routes/api/v1.php`; responses via `App\Support\Api\ApiResponse`
- Product config: `config/legalworkspace.php`

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Market price feed

The market-intelligence frontend reads the public `market_prices` table
directly through Supabase. It invokes the public `POST /api/market-prices/sync`
endpoint when the table is empty or its newest update is older than 24 hours.
The backend's `DATABASE_URL` must point to the same Supabase PostgreSQL project
as the frontend's `VITE_SUPABASE_URL`; the database role needs INSERT/UPDATE
rights on `market_prices`. The sync uses that PostgreSQL connection directly,
so no Supabase service-role key is required. For the Supabase pooler, use the
project-scoped username `postgres.<project-ref>` and require SSL. `DATABASE_URL`
is parsed for the pgsql host, port, database, and credentials; the configuration
rejects a bare `postgres` username for Supabase hosts instead of trying it.
The service tries the authenticated WFP feed when
`WFP_MARKET_PRICES_API_KEY` is configured, then an optional
`MARKET_PRICE_BULLETIN_URL`, and the public HDX WFP Tanzania CSV feed. External
requests time out after five seconds. If all feeds fail, a comprehensive
regional baseline is synced with `source=regional-baseline-estimate`; these
values are estimates, not live quotations. Prices are normalized to TZS/kg and
rows are upserted on `(market_key, crop, price_date)`.

Run `php artisan market-prices:sync` to import immediately. The scheduler runs
the same sync every six hours; configure the host cron to run
`php artisan schedule:run` every minute.

Configure the frontend with `VITE_SUPABASE_URL` and `VITE_SUPABASE_ANON_KEY`.
Only the anon/public key belongs in frontend configuration. The
`market_prices_public_select` migration grants the `anon` role read access to
public market prices; it does not grant anonymous writes. The Supabase table
also needs a unique constraint on `(market_key, crop, price_date)` for sync
upserts.

## AI assistant

Configure `GEMINI_API_KEY` in the backend environment, including the production
Vercel project. Text and image requests use Gemini 3.5 Flash Lite, with Gemini
3.5 Flash as a fallback if the primary model is unavailable or deprecated. The
API returns a clear configuration or upstream error instead of reporting a
successful empty reply when Gemini cannot respond.

The Add New Farm soil analyzer uses the authenticated `POST /api/ai/analyze-soil`
endpoint and returns a structured Swahili soil assessment. Apply
`database/migrations/2026_12_16_000000_expand_farm_soil_type_to_text.php`
before deploying so descriptive AI soil names can be saved.

## Soko la Wakulima

Run `supabase/migrations/20261214082500_create_harvest_marketplace.sql` in the
Supabase SQL editor after the application's `public.users` table exists. Public
read access is enabled for harvest listings. Buyer orders contain private
contact information and are read or changed only through Laravel's authenticated
API. The API performs listing and order writes with the backend database
connection; the browser never receives a Supabase service-role key.

Visitors can browse `/marketplace`; signed-in users manage listings and
incoming/outgoing orders at `/dashboard/marketplace`. Apply
`supabase/migrations/20261214101500_add_buyer_id_to_harvest_orders.sql` before
deploying the dashboard update so new buyer orders can be associated with their
account. Existing orders remain unattributed and will not appear in a buyer's
outgoing-order list.

Set `VITE_SUPABASE_URL` and `VITE_SUPABASE_ANON_KEY` in the frontend project for
the public listing feed and direct crop-photo uploads. The frontend uploads
images to the public `harvest-listings` bucket using the anon key and saves the
resulting public URL through the authenticated Laravel API; no backend
service-role key or signed-upload endpoint is required. Image uploads are
limited to JPEG, PNG, and WebP files up to 5 MB. Apply the storage object
policies in
`supabase/migrations/20261214094600_allow_public_harvest_photo_storage.sql`.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

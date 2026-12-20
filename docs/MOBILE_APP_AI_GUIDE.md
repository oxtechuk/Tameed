# Mobile App module — AI guide

> Context file for AI agents (and developers) who **build the Expo / React Native app** against this backend,
> or **change the module**. Every request and response below matches the real API (captured from the running code).
> Do not invent endpoints or fields: if something is missing, add it to the backend first.
> Postman collection: `docs/postman/mobile-app.postman_collection.json`.

## 1. What it is

`app/Modules/MobileApp` (module key `mobile-app`) is the backend of the store's mobile app (cars + finance requests,
Saudi market, Arabic first). It gives the app:

- startup config (forced / optional update, maintenance screen, contact info, branding)
- a home screen **driven from the admin dashboard**: slider, banners, brands, admin-picked car sections, in an admin-chosen order
- phone-number login (one-time code by SMS or WhatsApp), Sanctum bearer token, no passwords
- account: profile, favorites, the customer's finance requests, new request, account deletion
- analytics: installs, sessions, screens, car views, searches, banner views/taps (shown in the admin dashboard)

The **car catalog is NOT in this module**: cars, filters, car details, brands, offers, calculator, blog come from the
existing **Store API** `/api/v1/store/*` (same one the website uses). See §7.

### Availability (Enterprise only)

`module.json` has `"edition": "enterprise"`. The module works only when:

1. the server runs `SITEKIT_EDITION=enterprise` (`.env`), and
2. an admin enabled it in `/admin/modules`.

Otherwise `/api/v1/mobile/*` does not exist (404). `ModuleManager` exposes `requires_enterprise` / `available`
per module and refuses to enable an enterprise module on a standard install (API returns 403).

## 2. Conventions for every request

| Header | Value | Required |
|---|---|---|
| `Accept` | `application/json` | always |
| `Accept-Language` | `ar` or `en` (texts, car names, banner titles, messages come back in this language) | always |
| `X-Device-Id` | a UUID v4 the app generates **once** and keeps in SecureStore (one per install) | always (analytics and `/devices` return 422 without it) |
| `X-Platform` | `ios` or `android` | always |
| `X-App-Version` | app version, e.g. `1.0.0` (used for forced-update checks and analytics) | always |
| `Authorization` | `Bearer <token>` | after login |
| `Content-Type` | `application/json` | on POST/PUT |

Stateless API: no cookies, no CSRF, no session.

### Response envelope (every endpoint, success and error)

```json
{ "success": true, "message": "Operation completed successfully", "data": { }, "errors": null, "meta": null }
```

Paginated lists add `meta`:

```json
"meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1, "from": 1, "to": 1 }
```

### Errors

| Status | When | Body |
|---|---|---|
| 401 | no / invalid / revoked token on an account endpoint | `{"success":false,"message":"Unauthenticated.","data":null,"errors":null,"meta":null}` → clear the token, go to login |
| 403 | account blocked by an admin (`errors.code = ["account_blocked"]`), or login of a blocked account | show `message` |
| 404 | unknown section / car, or the module is disabled | |
| 422 | validation: `errors` = `{ field: [messages] }`, messages already in the request language | show `errors[field][0]` under the field |
| 429 | too many requests, or a new code asked within 60 s | show `message`, keep the resend countdown |
| 503 | the SMS / WhatsApp gateway failed to send the code | "try again" |

Validation example:

```json
{ "success": false, "message": "Validation failed", "data": null, "errors": { "phone": ["أدخل رقم جوال سعودي صحيح (مثال: 05xxxxxxxx)."] }, "meta": null }
```

### Formats

- Phone numbers: Saudi mobiles only. The API accepts `05xxxxxxxx`, `5xxxxxxxx`, `9665xxxxxxxx`, `+966 5x xxx xxxx`, Arabic digits;
  it always returns `05xxxxxxxx`.
- Dates: ISO 8601 strings (`2026-12-16T18:44:47+00:00`).
- Image fields are absolute URLs (or `null`).
- Money: numbers in SAR. Exception: `total_price` on bookings is a **decimal string** (`"136024.00"`); parse it with `Number()`.

## 3. App startup flow

1. Read/generate `device_id` (UUID) → SecureStore.
2. `GET /config`:
   - `update === "force"` → blocking screen with a button to `versions[Platform.OS].store_url`.
   - `update === "optional"` → dismissible "new version" prompt.
   - `maintenance.enabled` → full-screen `maintenance.message`.
   - `auth.guest_browsing === false` → require login before the tabs.
   - use `app_name`, `primary_color`, `store.header_logo`, `contact.{phone,whatsapp,email}`.
3. `POST /devices` once per launch (and again when the Expo push token changes).
4. Start an analytics session (§6) and send `app_open`.
5. `GET /home` and render the blocks.

## 4. Mobile API reference (`/api/v1/mobile`)

Route names: `v1.mobile.*` (see `app/Modules/MobileApp/routes/api.php`).

### Public (token optional: if sent, the device is linked to the customer)

#### `GET /config`

```json
{
  "app_name": "Zad Capital",
  "primary_color": "#1877F2",
  "versions": {
    "ios": { "min_version": "1.0.0", "latest_version": "1.0.0", "store_url": "" },
    "android": { "min_version": "1.0.0", "latest_version": "1.0.0", "store_url": "" }
  },
  "update": "none",
  "maintenance": { "enabled": false, "message": "التطبيق تحت الصيانة، نرجع لك قريباً." },
  "auth": { "guest_browsing": true, "otp_length": 4 },
  "contact": { "phone": null, "whatsapp": null, "email": null },
  "store": {
    "logo": null, "header_logo": null, "footer_logo": null, "favicon": null, "request_car_icon": null, "default_car_image": null,
    "site_name": "", "footer_text": "",
    "contact": { "email": "", "phone": "", "whatsapp": "", "address": "" },
    "social_media": [], "about_branches": []
  },
  "sections": ["featured", "new_arrivals", "best_deals"],
  "placements": ["home", "home_middle", "home_bottom", "cars", "offers", "car_details"],
  "store_api": "https://example.com/api/v1/store"
}
```

`update` is computed from `X-Platform` + `X-App-Version`: `force` (below min), `optional` (below latest), `none`.
`contact.*` falls back to the website contact details when the admin left them empty.

#### `GET /home` (cached 60 s on the client side, 10 min on the server; admin changes flush it)

```json
{
  "blocks": [
    { "key": "slider", "type": "slider", "items": [ BANNER ] },
    { "key": "brands", "type": "brands", "items": [ { "id": 1, "name": "تويوتا", "slug": "toyota", "logo": "https://..." } ] },
    { "key": "featured", "type": "cars", "title": "سيارات مميزة", "items": [ CAR_MINI ] }
  ],
  "generated_at": "2026-12-16T18:44:47+00:00"
}
```

Render the blocks **in the order received**; skip unknown `type`s (forward compatibility). Empty blocks are not sent.
Possible keys: `slider` (type `slider`), `banners` = middle banners and `home_bottom` (type `banners`), `brands`,
`featured` / `new_arrivals` / `best_deals` (type `cars`, have a `title`).

`BANNER`:

```json
{
  "id": 1, "type": "slider", "placement": "home",
  "title": "عرض رمضان", "subtitle": "خصم حتى 10%",
  "image": "https://example.com/storage/mobile-app/banners/slide.webp",
  "action": { "type": "car", "value": "camry-2025" }
}
```

`title` / `subtitle` may be `null` (image-only banner). `image` is already the language-specific image.
Slider images are 2:1 (1200×600), banners 3:1 or 2:1.

`action.type` → what a tap does:

| type | value | app behaviour |
|---|---|---|
| `none` | null | nothing |
| `car` | car slug | open car details (`GET /store/cars/{slug}`) |
| `brand` | brand id or slug | car list filtered `?brands[]=value` |
| `offer` | offer id | car list `?offer_id=value` |
| `category` | category id | car list `?category_id=value` |
| `search` | text | car list `?search=value` |
| `screen` | app screen name (e.g. `Calculator`) | navigate to that screen if it exists |
| `url` | https URL | open in browser (expo-web-browser) |

Send `banner_view` when a banner is shown and `banner_click` on tap, with `banner_id` (§6): this feeds the CTR in the dashboard.

`CAR_MINI` (same object as the Store API car lists):

```json
{
  "id": 12, "name": "كامري 2025", "slug": "camry-2025",
  "main_image": "https://...", "thumbnail": "https://...", "badge_color": null,
  "cash_price": 125000, "current_price": 125000, "savings": 0,
  "min_installment": 3500, "min_down_payment": 25000,
  "model": "Camry", "type": "sedan", "year": 2025, "specs": null, "colors": null,
  "is_featured": false, "availability_status": "available",
  "highlight": null, "is_current_year": false,
  "brand": { "id": 1, "name": "تويوتا" },
  "category": null
}
```

`highlight` ∈ `new_arrival | featured | trending | exclusive | null`.

#### `GET /banners?placement=cars&type=banner`

Both filters optional. `placement` ∈ `home, home_middle, home_bottom, cars, offers, car_details`, `type` ∈ `slider, banner`.
Returns `BANNER[]` (live ones only, in admin order). Use it for banners outside the home screen (cars list, offers, car details).

#### `GET /sections/{section}`

`section` ∈ `featured | new_arrivals | best_deals` (else 404). Returns up to 50 `CAR_MINI` in admin order ("see all").

#### `POST /devices`

```json
{ "platform": "ios", "app_version": "1.0.0", "os_version": "17.4", "model": "iPhone 15", "locale": "ar", "push_token": "ExponentPushToken[xxx]" }
```

`platform` required (`ios | android | web`), the rest optional. → `{ "device_id": "<uuid>", "registered": true }`.

#### `POST /analytics/events` (see §6)

### Login (`/auth`)

#### `POST /auth/otp/send` (throttle: 3/min per IP, 5/hour per phone; plus one code per 60 s per phone)

```json
{ "phone": "0551234567" }
```

```json
{ "phone": "0551234567", "expires_in": 300, "resend_after": 60, "registered": false }
```

`registered: false` → show the name field on the code screen (first sign-up). Code length = `config.auth.otp_length` (4–6).

#### `POST /auth/otp/verify` (throttle: 5/min)

```json
{ "phone": "0551234567", "code": "1234", "name": "سعد", "email": null, "device_name": "iPhone 15" }
```

`name` / `email` are used only when the account is new (or had none). Wrong code → 422 on `code`
(`invalid`, `expired`, or `too many attempts` after 5 wrong tries: ask for a new code).

```json
{
  "token": "1|juovYP0yWe3IK7SBeek3YjI30IOxwlTtVTESjovg9fe62797",
  "token_type": "Bearer",
  "is_new": true,
  "customer": { "id": 1, "name": "سعد", "phone": "0551234567", "email": null, "locale": "ar", "created_at": "2026-12-16T18:44:47+00:00" }
}
```

Store `token` in SecureStore. Tokens do not expire; they end on logout, account deletion or block.
The same phone on a new device simply logs in again (one token per device).

Store review: the admin can set a fixed review phone + code (settings → login) for Apple / Google reviewers; no SMS is sent for it.

#### `POST /auth/logout` (token) → revokes the current token only.

### Account (token required)

| Method | Path | Body | `data` |
|---|---|---|---|
| GET | `/me` | | `{ id, name, phone, email, locale, created_at, favorites_count, bookings_count }` |
| PUT | `/me` | `{ name?, email?, locale?: "ar"\|"en" }` (phone cannot change) | customer |
| DELETE | `/me` | | `null` (account, favorites and tokens deleted; required by both stores, put it in settings) |
| GET | `/me/favorites` | | `CAR_MINI[]` newest first (inactive cars hidden) |
| POST | `/me/favorites/{carId}` | | `{ car_id, favorite: true }` (idempotent; 404 for an inactive car) |
| DELETE | `/me/favorites/{carId}` | | `{ car_id, favorite: false }` |
| GET | `/me/bookings?page=1` | | paginated `BOOKING[]` |
| POST | `/me/bookings` | see below | `{ booking_id, status, monthly_installment, total_price, down_payment, duration_years }` (201) |

The server records `favorite_add` and `booking_created` analytics itself: do not send them from the app.

`BOOKING`:

```json
{
  "id": 1, "status": "new", "status_label": "جديد", "status_group": "active",
  "booking_type": "purchase", "down_payment": 20000, "duration_years": 5,
  "monthly_installment": 1934, "total_price": "136024.00",
  "car": CAR_MINI, "created_at": "2026-12-16T18:44:48+00:00"
}
```

`status_group` ∈ `active | lost` (`lost` = closed / rejected; `null` for a status added later without a group): use it for the
badge colour, and always show `status_label` (Arabic CRM label) as the text. `status` values: `new, contacted_no_answer,
recontact_client, waiting_documents, bank_review, approved, authorized, received, pending, waiting_supervisor_approval, lost_*`.

`POST /me/bookings` (throttle 10/min) takes the same fields as the website request (`POST /store/booking`);
the name and phone come from the logged-in customer (a `client_phone` sent by the app is ignored):

```json
{
  "car_id": 12,
  "booking_type": "purchase",
  "down_payment": 20000,
  "duration_years": 5,
  "location": "الرياض",
  "notes": null,
  "client_name": "optional, defaults to the account name",
  "client_email": null,
  "calculator_bank_id": null, "salary": null, "monthly_obligations": null, "employer_type": null,
  "years_of_service": null, "has_personal_loan": false, "has_mortgage_loan": false,
  "has_simah_default": false, "has_traffic_violations": false, "preferred_color": null, "monthly_installment": null
}
```

`booking_type` ∈ `test_drive | purchase | inquiry`, `duration_years` 1–10. Only `car_id` is required.
The request lands in the CRM exactly like a website request (lead, auto-assignment to a salesperson, notifications),
with source `mobile_app`.

## 5. Recommended app structure (Expo Router)

```
app/(tabs)/index.tsx        home: GET /mobile/home → <BlockRenderer>
app/(tabs)/cars.tsx         GET /store/cars (+ /store/cars/meta for filters), banners placement=cars
app/(tabs)/favorites.tsx    GET /mobile/me/favorites (login required)
app/(tabs)/account.tsx      /mobile/me, /mobile/me/bookings, logout, delete account
app/car/[slug].tsx          GET /store/cars/{slug}, favorite toggle, "request" → /mobile/me/bookings
app/login.tsx               otp/send → otp/verify
lib/api.ts                  axios instance + headers interceptor (see the admin page "ربط التطبيق")
lib/analytics.ts            event queue + session id (§6)
```

React Query keys: `['mobile','config']`, `['mobile','home',lang]`, `['mobile','me']`, `['mobile','favorites']`,
`['mobile','bookings']`, `['store','cars',filters]`, `['store','car',slug]`. Invalidate `favorites` / `me` after toggling.

## 6. Analytics contract

`POST /analytics/events` (throttle 120/min, token optional: send it when logged in):

```json
{
  "session_id": "8a5d2c1e-....",
  "events": [
    { "type": "app_open", "ts": 1765910400000 },
    { "type": "screen_view", "screen": "CarDetails" },
    { "type": "car_view", "car_id": 12, "name": "Camry 2025", "screen": "CarDetails" },
    { "type": "search", "name": "camry" },
    { "type": "banner_view", "banner_id": 3 },
    { "type": "banner_click", "banner_id": 3 },
    { "type": "whatsapp_click" },
    { "type": "call_click" },
    { "type": "share", "car_id": 12 }
  ]
}
```

→ `{ "stored": 9 }`

- 1–50 events per request. `type`: snake_case `^[a-z][a-z0-9_]{1,39}$`; custom types are accepted and show up in the dashboard.
- Optional per event: `name` (≤500, stored 150), `screen` (≤100), `car_id`, `banner_id`, `properties` (flat object: only scalar values kept, max 20 keys), `ts` (ms epoch; ignored if in the future or older than 24 h).
- `registered`, `login`, `booking_created` are server-only and dropped if sent.
- Standard types used by the dashboard: `app_open`, `screen_view` (+`screen`: "top screens"), `car_view` (+`car_id`: "top cars"),
  `search` (+`name` = the query: "top searches"), `banner_view` / `banner_click` (+`banner_id`: CTR), `call_click`, `whatsapp_click`, `share`.
- **Session**: generate a UUID on launch; generate a new one when the app comes back to the foreground after **30+ min** in the
  background (AppState). The server also starts a new session after 30 min of inactivity on the same id.
- **Batching**: queue in memory (persist to AsyncStorage), flush every 10–15 s, when the queue reaches 20, and on `AppState` → `background`.
  On failure keep the events and retry later. Never block the UI on analytics.
- Screen names: use stable English names (`Home`, `Cars`, `CarDetails`, `Favorites`, `Account`, `Login`, `Calculator`, `Offers`).

## 7. Store API used by the app (`/api/v1/store`, no auth)

Same envelope. Send the same headers (`Accept-Language` matters for names).

| Method | Path | Notes |
|---|---|---|
| GET | `/cars?page=1&per_page=12` | paginated `CAR_MINI`. Filters: `brands[]` (ids or slugs), `model_id`, `type`, `year`, `min_price`, `max_price`, `search` / `q`, `offer_id`, `category_id`, `brand_type_id`, `fuel`, `min_hp`, `max_hp`, `highlight`, `ids[]`, `sort` = `latest` (default) \| `price_asc` \| `price_desc` \| `year_desc` |
| GET | `/cars/meta` | filter facets (brands, types, years, price ranges...) |
| GET | `/cars/search?q=` | quick search |
| GET | `/cars/compare?ids[]=1&ids[]=2` | compare |
| GET | `/cars/{slug}` | full car (images, specs, offers, related cars). Counts a view: do not prefetch it |
| GET | `/brands`, `/brands/{brand}/models`, `/car-categories`, `/car-types` | catalog |
| GET | `/offers` | offers |
| GET | `/calculator/banks`, POST `/calculator/calculate` `{ car_id, down_payment_percentage?, period_months? (12..84), bank_id? }` | finance calculator |
| GET | `/faqs`, `/blog`, `/blog/{slug}`, `/settings/footer` | content |

## 8. Admin side (for agents changing the dashboard)

Employee session API `/api/v1/modules/mobile-app/*` (route names `api.v1.mobile-app.*`), UI `resources/react/admin/pages/MobileAppPage.tsx`
+ `resources/react/admin/components/mobile-app/*`, i18n `public/locales/admin/{ar,en}.json` → `mobile.*`.

| Endpoint | Who |
|---|---|
| `GET/PUT /settings` | admins |
| `GET /stats?from=&to=` | admins + permission `manage-module-mobile-app` |
| `GET /customers`, `GET /customers/{id}` | admins + permission |
| `PUT /customers/{id}` `{status: active\|blocked}` (blocking revokes all tokens) | admins |
| `GET/POST /banners`, `POST\|PUT /banners/{id}` (multipart: `image`, `image_en`, `title[ar]`...), `DELETE /banners/{id}`, `PUT /banners/reorder {ids}` | admins + permission |
| `GET /featured`, `PUT /featured/{section} {car_ids}` (replaces the section, keeps order), `GET /cars?search=` (picker) | admins + permission |

## 9. Backend map (for agents changing the module)

```
app/Modules/MobileApp/
  module.json                         key, "edition": "enterprise", admin path
  MobileAppServiceProvider.php        boots only on enterprise; binds OtpSender; Car saved/deleted → HomeBuilder::flush(); schedules mobile-app:prune
  routes/api.php                      all routes (public, auth, account, admin)
  database/migrations/...             ma_settings, ma_customers, ma_devices, ma_sessions, ma_events, ma_banners, ma_featured_cars, ma_favorites
  Models/                             MobileCustomer (Authenticatable + HasApiTokens, crmPhone()), MobileDevice, MobileSession, MobileEvent,
                                      MobileBanner (TYPES, PLACEMENTS, ACTIONS, scopeLive, toAppArray), MobileFeaturedCar (SECTIONS), MobileSettingRecord
  Services/MobileSettings.php         defaults + cached settings (versions, maintenance, auth, contact, home.blocks, section titles, retention)
  Services/OtpService.php             hashed codes in cache: 5 min TTL, 60 s resend, 5 tries; review phone bypass
  Services/TwilioOtpSender.php        OtpSender → TwilioWhatsAppService (SMS or WhatsApp; WhatsApp module when connected)
  Services/DeviceRegistry.php         X-Device-Id / X-Platform / X-App-Version → ma_devices
  Services/EventCollector.php         analytics batches, sessions (30 min), banner counters, server events (record())
  Services/HomeBuilder.php            home blocks, per-locale cache with a version key (flush() bumps it)
  Services/MobileStats.php            dashboard aggregates (portable SQL: MySQL + SQLite)
  Http/Middleware/AuthenticateMobileCustomer.php   Sanctum token must belong to a MobileCustomer; ":optional" for public routes
  Http/Controllers/{AppController,AuthController,AccountController,AdminMobileController}.php
  Console/PruneMobileAnalyticsCommand.php   mobile-app:prune (daily 04:45): events/sessions older than retention_days
  lang/{ar,en}/messages.php           API messages (mobile-app::messages.*)
tests/Feature/Modules/MobileAppTest.php
```

Rules when changing it:

- Customers keep phones as `05xxxxxxxx`; **leads and bookings store `9665xxxxxxxx`** (model mutators). Always query the CRM with `$customer->crmPhone()`.
- Anything that changes the home screen (banners, featured cars, settings, cars) must call `HomeBuilder::flush()`.
- Keep SQL portable (tests run on SQLite): no `FIELD()`, `DATE_FORMAT()`; use `ReportMetrics::day()`.
- Migrations are additive (new migration files only); enabling the module runs them (`ModuleManager::migrate`).
- The app reads `success / message / data / errors / meta`: keep that envelope for every new endpoint (`respondSuccess`, `respondPaginated`).
- Tests: `php artisan test --compact tests/Feature/Modules/MobileAppTest.php` (they set `sitekit.edition=enterprise`, fake the OtpSender, and disable the module again in `tearDown`).

## 10. Not built yet

- Sending push notifications (tokens are stored in `ma_devices.push_token`; a sender via the Expo Push API is the next step).
- Notifications for request status changes (can hook `BookingWorkflowService` + push).

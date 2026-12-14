# The phone app for shops

`kheengz-mobile` (Expo) runs a vendor's whole business, offline first (workspace D45,
`docs/plan-mobile-app.md`). This file says what the API does for it; the app's own code is in its repository.

## Who may sign in to it

`POST v1/auth/login` takes an optional `app`. The phone app sends `app: "shops"`; the website sends nothing and is
unchanged.

- With `app: "shops"`, an account that belongs to no vendor (Kheengz's own Admin and Staff, a buyer) is refused
  **before a token is made**: `403`, `code: "role_not_on_app"`, and a message pointing to the website's sign-in. No
  token means nothing can download to the phone. A vendor's owner or staff member signs in as usual.
- The checks run in this order: credentials, account active, the app's audience, email confirmed. So an applicant
  who has not confirmed the email (always a vendor) is asked for the code as on the web.
- Any other value of `app` is a validation error.

Why: Letshego's and MRDRS's field apps downloaded a site's data for any account and refused it afterwards, with no
way back (coding notes `project-inbox/`, 14 Dec 2026).

Test: `tests/Feature/Api/AuthTest.php` ("lets only vendors' people into the shop app").

## Still to come (plan §4)

- The sync: a "what changed since" probe on the server's clock, pages of 2,000 by `(updated_at, id)`, tombstones.
- Commands from the phone with an idempotency key (moving an order, a counter sale, stock changes), answered the same
  way twice.
- `edited_at`, `synced_at` and the device on every table the phone writes; `created_at` kept as the phone sent it.
- A token that stops matching (removed from the vendor's team) answers `role_not_on_app` on the next sync.

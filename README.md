<p align="center"><img src=".wordpress-org/icon-128x128.png" width="96" height="96" alt="HULO Business Credit logo"></p>

# HULO Business Credit (free)

WordPress.org edition; works on any WordPress site. No licence code and no outbound HTTP. WooCommerce is optional: `src/WooCommerce/` loads only when it is active.

- `src/` — `CreditMath`, `Allocation`, `Schedule`, `Rules` (pure); `Accounts`, `Settlements`, `Statements`, `Dunning`, `Reminders`, `Mailer`, `Payments` (HULO Payments, function_exists-guarded) (services); `AccountPage` (shortcode, block, printable statement), `Applications`, `Rest` (customer routes), `AdminRest` (admin routes under `/admin/`; writes reuse the `Admin\Actions` handlers and field types); `Admin/` (page, detail screens, dashboard `Widget`, admin-post dispatcher with declared, individually sanitised fields); `WooCommerce/` (gateway, Checkout block support, orders, My Account).
- Tables `{prefix}hulo_business_credit_*` (dbDelta, schema version option `hulo_business_credit_db_version`). The plugin version that last ran is kept in `hulo_business_credit_version`; a change (an update) queues the rewrite flush that `Plugin::maybeFlushRewrite()` runs at `init` 99. Money is integer minor units; dates are UTC.
- Customer REST routes return whitelisted fields only (`Rest::accountOut()`, `invoiceOut()`, `applicationOut()`, `statementOut()`, `settlementOut()`, `ledgerOut()`): no notes, review notes, admin user names or IP addresses. Use them for any new customer-facing response.
- SQL stays portable where it matters to SQLite (WordPress Playground): invoice numbers come from a compare-and-swap on the `seq` table, not `LAST_INSERT_ID()`.
- Queries are SQL literals passed straight to `$wpdb->prepare()` (`%i` for table names, `%d`/`%s` for values); `Repo::norm()`/`normAll()` only cast the integer columns of the rows that come back.
- Amounts typed into the admin forms go through `Money::parse()` (site or store separators, currency symbols; a figure it cannot read is refused with an error); machine values (WooCommerce totals, `type="number"` fields) through `Money::toMinor()`.
- Extension points (actions and filters) are listed at the top of `src/Plugin.php`; the separate Pro add-on uses only these and keeps all of its own code.
- Tests: `wp eval-file tests/run-tests.php` (with and without WooCommerce, HULO Payments and Pro).

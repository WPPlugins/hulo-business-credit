<?php
/**
 * Custom tables (dbDelta, stored schema version), activation and upgrade.
 * Re-running is idempotent; nothing is ever dropped here.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Install
{
    public const DB_VERSION = '2';
    public const OPTION = 'hulo_business_credit_db_version';
    /** The plugin version that last ran on this site: any change (an update) re-saves the rewrite rules. */
    public const VERSION_OPTION = 'hulo_business_credit_version';

    public const TABLES = ['account', 'application', 'limit_change', 'invoice', 'ledger', 'settlement', 'event', 'member', 'dunning_run', 'seq'];

    /**
     * The rewrite rules are flushed on the next request (Plugin::boot, init
     * priority 99), not here: the activation request never ran this plugin's
     * init hooks, so a flush now would leave out the My Account endpoint.
     */
    public static function activate(): void
    {
        self::install();
        AccountPage::ensurePage();
        update_option('hulo_business_credit_flush_rewrite', 1, false);
        update_option(self::VERSION_OPTION, HULO_BUSINESS_CREDIT_VERSION);
    }

    public static function deactivate(): void
    {
        Scheduler::clear(Dunning::HOOK);
        flush_rewrite_rules(false);
    }

    /**
     * Called on every boot: installs or upgrades when the stored schema version
     * differs. The account page is only created when no account page was ever
     * chosen, so a page the site owner removed (or "none") is never brought back
     * by an upgrade.
     *
     * An update (from WordPress.org, an uploaded zip or by hand) never runs the
     * activation hook, so a new plugin version also queues the rewrite flush:
     * the rules saved by an older version may lack My Account → Business credit.
     */
    public static function maybeUpgrade(): void
    {
        $flush = false;
        if (get_option(self::OPTION) !== self::DB_VERSION) {
            $stored = get_option(Settings::OPTION, []);
            self::install();
            if (!is_array($stored) || !array_key_exists('account_page_id', $stored)) {
                add_action('init', [AccountPage::class, 'ensurePage']);
            }
            $flush = true;
        }
        if (get_option(self::VERSION_OPTION) !== HULO_BUSINESS_CREDIT_VERSION) {
            update_option(self::VERSION_OPTION, HULO_BUSINESS_CREDIT_VERSION);
            $flush = true;
        }
        if ($flush) {
            update_option('hulo_business_credit_flush_rewrite', 1, false);
        }
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $t = static fn(string $n) => Util::table($n);
        $sql = [];
        $sql[] = "CREATE TABLE {$t('account')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  customer_id bigint(20) unsigned NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  currency varchar(8) NOT NULL DEFAULT 'GBP',
  credit_limit bigint(20) NOT NULL DEFAULT 0,
  temp_limit bigint(20) NULL,
  temp_limit_expires_at datetime NULL,
  terms_days int(11) NOT NULL DEFAULT 30,
  grace_days int(11) NOT NULL DEFAULT 0,
  require_po tinyint(1) NOT NULL DEFAULT 0,
  company_name varchar(191) NULL,
  company_number varchar(64) NULL,
  vat_number varchar(64) NULL,
  billing_email varchar(191) NULL,
  notes text NULL,
  hold_reason varchar(255) NULL,
  suspended_at datetime NULL,
  approved_at datetime NULL,
  approved_by varchar(191) NULL,
  closed_at datetime NULL,
  review_at datetime NULL,
  review_note varchar(500) NULL,
  review_notified_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY customer_id (customer_id),
  KEY status (status)
) $c;";
        $sql[] = "CREATE TABLE {$t('application')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  customer_id bigint(20) unsigned NULL,
  email varchar(191) NOT NULL,
  company_name varchar(191) NOT NULL,
  company_number varchar(64) NULL,
  vat_number varchar(64) NULL,
  contact_name varchar(191) NULL,
  phone varchar(64) NULL,
  website varchar(191) NULL,
  requested_limit bigint(20) NOT NULL DEFAULT 0,
  requested_terms int(11) NOT NULL DEFAULT 30,
  currency varchar(8) NOT NULL DEFAULT 'GBP',
  trading_since varchar(32) NULL,
  trade_references text NULL,
  message text NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  source varchar(16) NOT NULL DEFAULT 'storefront',
  decision_note text NULL,
  decided_by varchar(191) NULL,
  decided_at datetime NULL,
  account_id bigint(20) unsigned NULL,
  ip varchar(64) NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY customer_id (customer_id),
  KEY email (email),
  KEY created_at (created_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('limit_change')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  old_limit bigint(20) NOT NULL,
  new_limit bigint(20) NOT NULL,
  kind varchar(16) NOT NULL DEFAULT 'permanent',
  expires_at datetime NULL,
  reason varchar(500) NULL,
  actor_name varchar(191) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY account_created (account_id,created_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('invoice')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL,
  placed_by bigint(20) unsigned NULL,
  source varchar(16) NOT NULL DEFAULT 'manual',
  order_id bigint(20) unsigned NULL,
  order_number varchar(64) NULL,
  invoice_number varchar(64) NOT NULL,
  currency varchar(8) NOT NULL DEFAULT 'GBP',
  amount bigint(20) NOT NULL,
  paid bigint(20) NOT NULL DEFAULT 0,
  late_fee bigint(20) NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT 'open',
  issued_at datetime NOT NULL,
  due_at datetime NOT NULL,
  paid_at datetime NULL,
  purchase_order varchar(128) NULL,
  line_items text NULL,
  last_reminder_at datetime NULL,
  last_fee_applied_at datetime NULL,
  pay_link_ref varchar(191) NULL,
  notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY invoice_number (invoice_number),
  KEY account_status (account_id,status),
  KEY status_due (status,due_at),
  KEY order_id (order_id),
  KEY issued_at (issued_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('ledger')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  kind varchar(16) NOT NULL,
  amount bigint(20) NOT NULL,
  currency varchar(8) NOT NULL DEFAULT 'GBP',
  invoice_id bigint(20) unsigned NULL,
  settlement_id bigint(20) unsigned NULL,
  order_id bigint(20) unsigned NULL,
  reference varchar(191) NULL,
  note varchar(500) NULL,
  actor_name varchar(191) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY account_created (account_id,created_at),
  KEY invoice_id (invoice_id),
  KEY settlement_id (settlement_id),
  KEY kind_created (kind,created_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('settlement')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  method varchar(16) NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'completed',
  amount bigint(20) NOT NULL,
  currency varchar(8) NOT NULL DEFAULT 'GBP',
  reference varchar(191) NULL,
  provider_ref varchar(191) NULL,
  received_at datetime NOT NULL,
  allocations text NOT NULL,
  unallocated bigint(20) NOT NULL DEFAULT 0,
  refunded bigint(20) NOT NULL DEFAULT 0,
  note varchar(500) NULL,
  actor_name varchar(191) NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY provider_ref (provider_ref),
  KEY account_received (account_id,received_at),
  KEY received_at (received_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('event')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NULL,
  type varchar(64) NOT NULL,
  payload text NULL,
  actor_name varchar(191) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY account_created (account_id,created_at),
  KEY type_created (type,created_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('member')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL,
  role varchar(16) NOT NULL DEFAULT 'buyer',
  added_by varchar(191) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY account_customer (account_id,customer_id),
  KEY customer_id (customer_id)
) $c;";
        $sql[] = "CREATE TABLE {$t('dunning_run')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  ran_at datetime NOT NULL,
  trigger_name varchar(16) NOT NULL DEFAULT 'cron',
  marked_overdue int(11) NOT NULL DEFAULT 0,
  errors int(11) NOT NULL DEFAULT 0,
  report text NULL,
  PRIMARY KEY  (id),
  KEY ran_at (ran_at)
) $c;";
        $sql[] = "CREATE TABLE {$t('seq')} (
  name varchar(32) NOT NULL,
  value bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (name)
) $c;";
        foreach ($sql as $q) {
            dbDelta($q);
        }
        $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (name, value) VALUES (%s, %d)', Util::table('seq'), 'invoice', 0)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        update_option(self::OPTION, self::DB_VERSION, false);
        /** After the tables are created or upgraded. */
        do_action('hulo_business_credit_installed');
    }

    /**
     * Next value of a named sequence (invoice numbers). Portable SQL, no
     * MySQL-only functions (so it also runs on the SQLite database of
     * WordPress Playground): read the value, then move it on with a
     * compare-and-swap UPDATE that succeeds for one caller only. A caller that
     * loses the race reads again, so parallel requests never get the same number.
     */
    public static function nextSeq(string $name): int
    {
        global $wpdb;
        $t = Util::table('seq');
        $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (name, value) VALUES (%s, 0)', $t, $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        for ($try = 0; $try < 200; $try++) {
            // A current read (FOR UPDATE) even inside a caller's transaction; SQLite drops the clause.
            $cur = $wpdb->get_var($wpdb->prepare('SELECT value FROM %i WHERE name = %s FOR UPDATE', $t, $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; read fresh on every try
            if ($cur === null) {
                break;
            }
            $next = (int) $cur + 1;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; compare-and-swap on the sequence row
            if ((int) $wpdb->query($wpdb->prepare('UPDATE %i SET value = %d WHERE name = %s AND value = %d', $t, $next, $name, (int) $cur)) === 1) {
                return $next;
            }
            usleep(random_int(1000, 5000) * min($try + 1, 10)); // another request took this number: back off a little and read again
        }
        throw new BcError('sequence_busy', esc_html__('Could not number the invoice — please try again in a moment.', 'hulo-business-credit'), 503);
    }

    public static function tablesExist(): bool
    {
        global $wpdb;
        foreach (self::TABLES as $n) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', Util::table($n))) !== Util::table($n)) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
                return false;
            }
        }
        return true;
    }
}

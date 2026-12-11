<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

/** Creates and upgrades the plugin's two tables (dbDelta), once per schema version. */
final class Schema
{
    public const VERSION = '1';
    public const OPTION = 'layoutsync_db_version';

    public static function events(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'layoutsync_events';
    }

    public static function blobs(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'layoutsync_blobs';
    }

    public static function ensure(): void
    {
        if (get_option(self::OPTION) === self::VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $events = self::events();
        $blobs = self::blobs();

        // dbDelta syntax: one column per line, two spaces after PRIMARY KEY.
        dbDelta("CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  item varchar(191) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  action varchar(20) NOT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  tab varchar(64) DEFAULT NULL,
  created_at bigint(20) unsigned NOT NULL,
  before_hash char(64) DEFAULT NULL,
  after_hash char(64) DEFAULT NULL,
  group_id varchar(32) NOT NULL,
  label varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY kind_item (kind,item,id),
  KEY created_at (created_at),
  KEY before_hash (before_hash),
  KEY after_hash (after_hash)
) {$charset};
CREATE TABLE {$blobs} (
  hash char(64) NOT NULL,
  data longblob NOT NULL,
  size int(10) unsigned NOT NULL,
  PRIMARY KEY  (hash)
) {$charset};");

        update_option(self::OPTION, self::VERSION, false);
    }

    public static function drop(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . self::events());
        $wpdb->query('DROP TABLE IF EXISTS ' . self::blobs());
        delete_option(self::OPTION);
    }
}

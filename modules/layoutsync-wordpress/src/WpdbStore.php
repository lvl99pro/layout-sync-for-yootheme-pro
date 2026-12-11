<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Store;

/** Store on two custom tables; content gzip-compressed. Every query is prepared. */
final class WpdbStore implements Store
{
    private const MAX_ROWS = 1_000_000;

    public function putBlob(string $hash, string $json): void
    {
        global $wpdb;
        $data = gzcompress($json, 6);
        $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . Schema::blobs() . ' (hash, data, size) VALUES (%s, %s, %d)',
            $hash,
            $data === false ? $json : $data,
            strlen($json),
        ));
    }

    public function blob(string $hash): ?string
    {
        global $wpdb;
        $data = $wpdb->get_var($wpdb->prepare('SELECT data FROM ' . Schema::blobs() . ' WHERE hash = %s', $hash));
        if (!is_string($data)) {
            return null;
        }

        $json = @gzuncompress($data);

        return $json === false ? $data : $json;
    }

    public function add(Event $event): int
    {
        global $wpdb;
        $wpdb->insert(Schema::events(), [
            'kind' => $event->kind->value,
            'item' => $event->item,
            'name' => mb_substr($event->name, 0, 255),
            'action' => $event->action,
            'author_id' => $event->authorId,
            'tab' => $event->tab,
            'created_at' => $event->createdAt,
            'before_hash' => $event->beforeHash,
            'after_hash' => $event->afterHash,
            'group_id' => $event->groupId,
            'label' => $event->label,
        ], ['%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s']);

        return (int) $wpdb->insert_id;
    }

    public function get(int $id): ?Event
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::events() . ' WHERE id = %d', $id), ARRAY_A);

        return is_array($row) ? self::event($row) : null;
    }

    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array
    {
        global $wpdb;
        $where = ['1 = 1'];
        $args = [];
        if ($kind !== null) {
            $where[] = 'kind = %s';
            $args[] = $kind->value;
        }
        if ($item !== null) {
            $where[] = 'item = %s';
            $args[] = $item;
        }
        foreach ([['author_id = %d', $author], ['created_at >= %d', $since], ['created_at <= %d', $until]] as [$clause, $value]) {
            if ($value !== null) {
                $where[] = $clause;
                $args[] = $value;
            }
        }
        $args[] = max(0, min($limit, self::MAX_ROWS));
        $args[] = max(0, $offset);

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Schema::events() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT %d OFFSET %d',
            ...$args,
        ), ARRAY_A);

        return array_values(array_map(self::event(...), is_array($rows) ? $rows : []));
    }

    public function items(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT DISTINCT kind, item FROM ' . Schema::events(), ARRAY_A);
        $pairs = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $kind = Kind::tryFrom((string) $row['kind']);
            if ($kind !== null) {
                $pairs[] = [$kind, (string) $row['item']];
            }
        }

        return $pairs;
    }

    public function label(int $id, ?string $label): void
    {
        global $wpdb;
        $wpdb->update(Schema::events(), ['label' => $label === null ? null : mb_substr($label, 0, 255)], ['id' => $id], ['%s'], ['%d']);
    }

    public function delete(array $ids): void
    {
        global $wpdb;
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $wpdb->query($wpdb->prepare(
                'DELETE FROM ' . Schema::events() . ' WHERE id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')',
                ...$chunk,
            ));
        }
    }

    public function pruneBlobs(): int
    {
        global $wpdb;
        $events = Schema::events();
        $deleted = $wpdb->query('DELETE b FROM ' . Schema::blobs() . " b
            LEFT JOIN {$events} e1 ON e1.before_hash = b.hash
            LEFT JOIN {$events} e2 ON e2.after_hash = b.hash
            WHERE e1.id IS NULL AND e2.id IS NULL");

        return is_int($deleted) ? $deleted : 0;
    }

    /** @param array<string, mixed> $row */
    private static function event(array $row): Event
    {
        $str = static fn(string $key): ?string => isset($row[$key]) && $row[$key] !== '' ? (string) $row[$key] : null;

        return new Event(
            (int) $row['id'],
            Kind::from((string) $row['kind']),
            (string) $row['item'],
            (string) $row['name'],
            (string) $row['action'],
            (int) $row['author_id'],
            $str('tab'),
            (int) $row['created_at'],
            $str('before_hash'),
            $str('after_hash'),
            (string) $row['group_id'],
            $str('label'),
        );
    }
}

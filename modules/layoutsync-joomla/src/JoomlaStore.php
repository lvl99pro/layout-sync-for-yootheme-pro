<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Store;

/** Store on `#__layoutsync_events` / `#__layoutsync_blobs` (created by the install SQL). Bound parameters only. */
final class JoomlaStore implements Store
{
    private const MAX_ROWS = 1_000_000;
    private const EVENTS = '#__layoutsync_events';
    private const BLOBS = '#__layoutsync_blobs';

    public function putBlob(string $hash, string $json): void
    {
        if ($this->hasBlob($hash)) {
            return;
        }

        $db = Db::db();
        $compressed = gzcompress($json, 6);
        $data = $compressed === false ? $json : $compressed;
        $size = strlen($json);
        $query = $db->getQuery(true)
            ->insert($db->quoteName(self::BLOBS))
            ->columns($db->quoteName(['hash', 'data', 'size']))
            ->values(':hash, :data, :size')
            ->bind(':hash', $hash)
            ->bind(':data', $data, ParameterType::LARGE_OBJECT)
            ->bind(':size', $size, ParameterType::INTEGER);

        try {
            $db->setQuery($query)->execute();
        } catch (ExecutionFailureException $e) {
            // A concurrent save stored the same content first: equal hash, equal content.
            if (!$this->hasBlob($hash)) {
                throw $e;
            }
        }
    }

    public function blob(string $hash): ?string
    {
        $db = Db::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('data'))
            ->from($db->quoteName(self::BLOBS))
            ->where($db->quoteName('hash') . ' = :hash')
            ->bind(':hash', $hash);
        $data = $db->setQuery($query)->loadResult();
        if (!is_string($data)) {
            return null;
        }

        $json = @gzuncompress($data);

        return $json === false ? $data : $json;
    }

    public function add(Event $event): int
    {
        $db = Db::db();
        $row = (object) [
            'id' => null,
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
        ];
        $db->insertObject(self::EVENTS, $row, 'id');

        // insertObject() writes the auto-increment id back into the object.
        return (int) ($row->id ?? 0);
    }

    public function get(int $id): ?Event
    {
        $db = Db::db();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName(self::EVENTS))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadAssoc();

        return is_array($row) ? self::event($row) : null;
    }

    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array
    {
        $db = Db::db();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName(self::EVENTS))
            ->order($db->quoteName('id') . ' DESC');
        if ($kind !== null) {
            $value = $kind->value;
            $query->where($db->quoteName('kind') . ' = :kind')->bind(':kind', $value);
        }
        if ($item !== null) {
            $query->where($db->quoteName('item') . ' = :item')->bind(':item', $item);
        }
        if ($author !== null) {
            $query->where($db->quoteName('author_id') . ' = :author')->bind(':author', $author, ParameterType::INTEGER);
        }
        if ($since !== null) {
            $query->where($db->quoteName('created_at') . ' >= :since')->bind(':since', $since, ParameterType::INTEGER);
        }
        if ($until !== null) {
            $query->where($db->quoteName('created_at') . ' <= :until')->bind(':until', $until, ParameterType::INTEGER);
        }
        $rows = $db->setQuery($query, max(0, $offset), max(0, min($limit, self::MAX_ROWS)))->loadAssocList();

        return array_map(self::event(...), $rows);
    }

    public function items(): array
    {
        $db = Db::db();
        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('kind') . ', ' . $db->quoteName('item'))
            ->from($db->quoteName(self::EVENTS));
        $pairs = [];
        foreach ($db->setQuery($query)->loadAssocList() as $row) {
            $kind = Kind::tryFrom((string) $row['kind']);
            if ($kind !== null) {
                $pairs[] = [$kind, (string) $row['item']];
            }
        }

        return $pairs;
    }

    public function label(int $id, ?string $label): void
    {
        $db = Db::db();
        $row = (object) ['id' => $id, 'label' => $label === null ? null : mb_substr($label, 0, 255)];
        $db->updateObject(self::EVENTS, $row, 'id', true);
    }

    public function delete(array $ids): void
    {
        $db = Db::db();
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $query = $db->getQuery(true)
                ->delete($db->quoteName(self::EVENTS))
                ->whereIn($db->quoteName('id'), $chunk);
            $db->setQuery($query)->execute();
        }
    }

    public function pruneBlobs(): int
    {
        $db = Db::db();
        $blobs = $db->quoteName(self::BLOBS);
        $events = $db->quoteName(self::EVENTS);
        $db->setQuery("DELETE b FROM {$blobs} b
            LEFT JOIN {$events} e1 ON e1.before_hash = b.hash
            LEFT JOIN {$events} e2 ON e2.after_hash = b.hash
            WHERE e1.id IS NULL AND e2.id IS NULL")->execute();

        return $db->getAffectedRows();
    }

    private function hasBlob(string $hash): bool
    {
        $db = Db::db();
        $query = $db->getQuery(true)
            ->select('1')
            ->from($db->quoteName(self::BLOBS))
            ->where($db->quoteName('hash') . ' = :hash')
            ->bind(':hash', $hash);

        return $db->setQuery($query, 0, 1)->loadResult() !== null;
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

<?php
declare(strict_types=1);

namespace App\Services\Backups;

use Generator;
use InflateContext;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reads a gzip-compressed JSON logical archive incrementally.
 *
 * The archive is `{"meta":…,"schema":…,"tables":{"name":[row,…],…}}`. Decoding
 * it in one `json_decode` holds the whole tenant as PHP arrays, several times
 * the JSON size. This reader inflates a chunk at a time, decodes every
 * top-level value except `tables` whole, and decodes table rows one at a time,
 * so memory tracks the compressed archive plus one row.
 */
final class LogicalArchiveReader
{
    public const DECOMPRESS_ERROR = 'Failed to decompress backup data — wrong key or corrupt file';
    public const STRUCTURE_ERROR = 'Invalid backup file structure';

    private const COMPACT_AFTER_BYTES = 4194304;

    private InflateContext $inflate;

    private int $offset = 0;

    private string $buffer = '';

    private int $pos = 0;

    private bool $finished = false;

    /**
     * Constructor.
     *
     * @param string $compressed Gzip-compressed archive bytes
     * @param int $chunkSize Compressed bytes inflated per read
     */
    public function __construct(private readonly string $compressed, private readonly int $chunkSize = 262144)
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Archive chunk size must be positive.');
        }
    }

    /**
     * Read the whole archive once, decoding and checking every value.
     *
     * @param list<string> $loadTables Tables whose rows are returned in memory
     * @return array{top: array<string, mixed>, has_tables: bool, row_counts: array<string, int>,
     *   loaded: array<string, list<array<string, mixed>>>}
     */
    public function scan(array $loadTables = []): array
    {
        $load = array_fill_keys($loadTables, true);
        $result = ['top' => [], 'has_tables' => false, 'row_counts' => [], 'loaded' => []];
        foreach ($this->events(true) as $event) {
            if ($event[0] === 'key') {
                $result['top'][$event[1]] = $event[2];
                continue;
            }
            if ($event[0] === 'tables') {
                $result['has_tables'] = true;
                continue;
            }
            [, $table, $rows] = $event;
            if (array_key_exists($table, $result['row_counts'])) {
                throw new RuntimeException(self::STRUCTURE_ERROR);
            }
            $count = 0;
            $keep = isset($load[$table]);
            if ($keep) {
                $result['loaded'][$table] = [];
            }
            foreach ($rows as $row) {
                $count++;
                if ($keep) {
                    $result['loaded'][$table][] = $row;
                }
            }
            $result['row_counts'][$table] = $count;
        }

        return $result;
    }

    /**
     * Stream each table's rows in archive order.
     *
     * Consume (or skip) one table's rows before advancing to the next table;
     * rows that are skipped are read and discarded.
     *
     * @return \Generator<string, \Generator<int, array<string, mixed>>>
     */
    public function tables(): Generator
    {
        foreach ($this->events(false) as $event) {
            if ($event[0] === 'table') {
                yield $event[1] => $event[2];
            }
        }
    }

    /**
     * @return \Generator<int, array{0: string, 1?: mixed, 2?: mixed}>
     */
    private function events(bool $decodeTopLevel): Generator
    {
        $this->start();
        $this->expect('{');
        $first = true;
        $seen = [];
        while (true) {
            if ($this->peek() === '}') {
                $this->pos++;
                break;
            }
            if (!$first) {
                $this->expect(',');
            }
            $first = false;
            $key = $this->readString();
            if (isset($seen[$key])) {
                throw new RuntimeException(self::STRUCTURE_ERROR);
            }
            $seen[$key] = true;
            $this->expect(':');
            if ($key === 'tables') {
                yield ['tables'];
                yield from $this->tableEvents();
                continue;
            }
            $raw = $this->readValueRaw();
            yield ['key', $key, $decodeTopLevel ? $this->decode($raw) : null];
        }
        if ($this->peek() !== null) {
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }
        if (
            inflate_get_status($this->inflate) !== ZLIB_STREAM_END
            || inflate_get_read_len($this->inflate) !== strlen($this->compressed)
        ) {
            throw new RuntimeException(self::DECOMPRESS_ERROR);
        }
    }

    /**
     * @return \Generator<int, array{0: string, 1: string, 2: \Generator<int, array<string, mixed>>}>
     */
    private function tableEvents(): Generator
    {
        $opening = $this->peek();
        if ($opening === '[') {
            // json_encode writes an empty table map as [].
            $this->pos++;
            $this->expect(']');

            return;
        }
        if ($opening !== '{') {
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }
        $this->pos++;
        $first = true;
        while (true) {
            if ($this->peek() === '}') {
                $this->pos++;

                return;
            }
            if (!$first) {
                $this->expect(',');
            }
            $first = false;
            $table = $this->readString();
            $this->expect(':');
            $rows = $this->tableRows();
            yield ['table', $table, $rows];
            while ($rows->valid()) {
                $rows->next();
            }
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function tableRows(): Generator
    {
        if ($this->peek() !== '[') {
            // Treating malformed data as an empty table would discard its rows on restore.
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }
        $this->pos++;
        $first = true;
        while (true) {
            if ($this->peek() === ']') {
                $this->pos++;

                return;
            }
            if (!$first) {
                $this->expect(',');
            }
            $first = false;
            if ($this->peek() !== '{') {
                throw new RuntimeException(self::STRUCTURE_ERROR);
            }
            $row = $this->decode($this->readValueRaw());
            if (!is_array($row)) {
                throw new RuntimeException(self::STRUCTURE_ERROR);
            }
            yield $row;
        }
    }

    /**
     * Begin a fresh pass over the archive.
     */
    private function start(): void
    {
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            throw new RuntimeException(self::DECOMPRESS_ERROR);
        }
        $this->inflate = $inflate;
        $this->offset = 0;
        $this->buffer = '';
        $this->pos = 0;
        $this->finished = false;
    }

    /**
     * Skip whitespace and return the next character, or null at the end.
     */
    private function peek(): ?string
    {
        while (true) {
            $this->pos += strspn($this->buffer, " \t\n\r", $this->pos);
            if ($this->pos < strlen($this->buffer)) {
                return $this->buffer[$this->pos];
            }
            if (!$this->refill()) {
                return null;
            }
        }
    }

    /**
     * Consume one structural character or fail.
     */
    private function expect(string $character): void
    {
        $next = $this->peek();
        if ($next === null) {
            $this->failAtEnd();
        }
        if ($next !== $character) {
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }
        $this->pos++;
    }

    /**
     * Read the next value, which must be a JSON string.
     */
    private function readString(): string
    {
        if ($this->peek() !== '"') {
            if ($this->peek() === null) {
                $this->failAtEnd();
            }
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }
        $value = $this->decode($this->readValueRaw());
        if (!is_string($value)) {
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }

        return $value;
    }

    /**
     * Return the raw JSON text of the next value without decoding it.
     */
    private function readValueRaw(): string
    {
        $first = $this->peek();
        if ($first === null) {
            $this->failAtEnd();
        }
        if ($this->pos > self::COMPACT_AFTER_BYTES) {
            $this->buffer = substr($this->buffer, $this->pos);
            $this->pos = 0;
        }
        $start = $this->pos;
        $index = $start;

        if ($first !== '{' && $first !== '[' && $first !== '"') {
            while (true) {
                $index += strcspn($this->buffer, ",}] \t\n\r", $index);
                if ($index < strlen($this->buffer) || !$this->refill()) {
                    return $this->take($start, $index);
                }
            }
        }

        $depth = 0;
        $inString = false;
        while (true) {
            $length = strlen($this->buffer);
            while ($index < $length) {
                if ($inString) {
                    $index += strcspn($this->buffer, '"\\', $index);
                    if ($index >= $length) {
                        break;
                    }
                    if ($this->buffer[$index] === '\\') {
                        if ($index + 1 >= $length) {
                            break;
                        }
                        $index += 2;
                        continue;
                    }
                    $inString = false;
                    $index++;
                    if ($depth === 0) {
                        return $this->take($start, $index);
                    }
                    continue;
                }
                $index += strcspn($this->buffer, '{}[]"', $index);
                if ($index >= $length) {
                    break;
                }
                $character = $this->buffer[$index];
                $index++;
                if ($character === '"') {
                    $inString = true;
                } elseif ($character === '{' || $character === '[') {
                    $depth++;
                } else {
                    $depth--;
                    if ($depth === 0) {
                        return $this->take($start, $index);
                    }
                    if ($depth < 0) {
                        throw new RuntimeException(self::STRUCTURE_ERROR);
                    }
                }
            }
            if (!$this->refill()) {
                $this->failAtEnd();
            }
        }
    }

    /**
     * Return buffer text and move past it.
     */
    private function take(int $start, int $end): string
    {
        $this->pos = $end;

        return substr($this->buffer, $start, $end - $start);
    }

    /**
     * Decode one raw JSON value.
     */
    private function decode(string $raw): mixed
    {
        $value = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(self::STRUCTURE_ERROR);
        }

        return $value;
    }

    /**
     * Inflate the next compressed chunk into the buffer.
     *
     * @return bool False once the compressed input is exhausted
     */
    private function refill(): bool
    {
        if ($this->finished) {
            return false;
        }
        $chunk = substr($this->compressed, $this->offset, $this->chunkSize);
        $this->offset += strlen($chunk);
        $last = $this->offset >= strlen($this->compressed);

        $warning = false;
        set_error_handler(static function () use (&$warning): bool {
            $warning = true;

            return true;
        });
        try {
            $output = inflate_add($this->inflate, $chunk, $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
        } finally {
            restore_error_handler();
        }
        if ($output === false || $warning) {
            throw new RuntimeException(self::DECOMPRESS_ERROR);
        }
        if ($last) {
            $this->finished = true;
        }
        $this->buffer .= $output;

        return true;
    }

    /**
     * The JSON ended early: a truncated or corrupt archive, or malformed JSON.
     *
     * @return never
     */
    private function failAtEnd(): never
    {
        if (inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
            throw new RuntimeException(self::DECOMPRESS_ERROR);
        }

        throw new RuntimeException(self::STRUCTURE_ERROR);
    }
}

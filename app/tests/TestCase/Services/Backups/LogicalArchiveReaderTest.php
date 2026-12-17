<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Backups;

use App\Services\Backups\LogicalArchiveReader;
use Cake\TestSuite\TestCase;
use RuntimeException;

class LogicalArchiveReaderTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'meta' => ['version' => 2, 'tables' => ['alpha', 'empty', 'zeta']],
            'schema' => ['version' => 1, 'tables' => ['alpha' => ['columns' => []]]],
            'tables' => [
                'alpha' => [
                    ['id' => 1, 'name' => 'Brace } bracket ] quote " backslash \\ end'],
                    ['id' => 2, 'name' => null, 'json' => '{"nested":[1,2,{"a":"b"}]}'],
                    ['id' => 3, 'name' => 'Ünïcode / slash', 'n' => 1.5, 'flag' => true],
                ],
                'empty' => [],
                'zeta' => [['id' => 9, 'note' => str_repeat('x', 5000) . '\\']],
            ],
        ];
    }

    public function testScanMatchesWholeDecodeAtEveryChunkSize(): void
    {
        $payload = $this->payload();
        $compressed = (string)gzencode((string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        foreach ([1, 2, 7, 64, 4096, 1 << 20] as $chunkSize) {
            $scan = (new LogicalArchiveReader($compressed, $chunkSize))->scan(['alpha']);

            $this->assertSame($payload['meta'], $scan['top']['meta'], "chunk {$chunkSize}");
            $this->assertSame($payload['schema'], $scan['top']['schema']);
            $this->assertTrue($scan['has_tables']);
            $this->assertSame(['alpha' => 3, 'empty' => 0, 'zeta' => 1], $scan['row_counts']);
            $this->assertSame(['alpha' => $payload['tables']['alpha']], $scan['loaded']);
        }
    }

    public function testTablesStreamEveryRowInOrderAndSkipsUnreadTables(): void
    {
        $payload = $this->payload();
        $compressed = (string)gzencode((string)json_encode($payload, JSON_PRETTY_PRINT));
        $reader = new LogicalArchiveReader($compressed, 3);

        $seen = [];
        foreach ($reader->tables() as $table => $rows) {
            if ($table === 'alpha') {
                // Read only part of a table; the reader must skip the rest.
                foreach ($rows as $row) {
                    $seen[] = [$table, $row['id']];
                    break;
                }
                continue;
            }
            foreach ($rows as $row) {
                $seen[] = [$table, $row['id']];
            }
        }

        $this->assertSame([['alpha', 1], ['zeta', 9]], $seen);
        $this->assertSame(
            $payload['tables']['zeta'],
            (new LogicalArchiveReader($compressed, 3))->scan(['zeta'])['loaded']['zeta'],
        );
    }

    public function testEmptyTableMapEncodedAsListIsAccepted(): void
    {
        $compressed = (string)gzencode('{"meta":{"version":2},"schema":{},"tables":[]}');

        $scan = (new LogicalArchiveReader($compressed))->scan();

        $this->assertTrue($scan['has_tables']);
        $this->assertSame([], $scan['row_counts']);
    }

    public function testCorruptOrTruncatedArchivesFailWithTheDecompressError(): void
    {
        $compressed = (string)gzencode((string)json_encode($this->payload()));
        foreach (['not gzip at all', substr($compressed, 0, (int)(strlen($compressed) / 2)), '', $compressed . 'x'] as $input) {
            try {
                (new LogicalArchiveReader($input, 16))->scan();
                $this->fail('Expected a decompress error.');
            } catch (RuntimeException $exception) {
                $this->assertSame(LogicalArchiveReader::DECOMPRESS_ERROR, $exception->getMessage());
            }
        }
    }

    public function testMalformedJsonFailsWithTheStructureError(): void
    {
        $inputs = [
            'not json',
            '{"meta":{"version":2},"tables":{"a":[{"id":1},]}}',
            '{"meta":{"version":2},"tables":{"a":[1]}}',
            '{"meta":{"version":2},"tables":{"a":[[1,2]]}}',
            '{"meta":{"version":2},"tables":{"a":null}}',
            '{"meta":{"version":2},"tables":{"a":{"id":1}}}',
            '{"meta":{"version":2},"tables":{"a":[]},"tables":{"b":[]}}',
            '{"meta":{"version":2},"meta":{"version":1},"tables":{}}',
            '{"meta":{"version":2},"tables":{"a":[],"a":[]}}',
            '{"meta":{"version":2},"tables":"nope"}',
            '{"meta":{"version":2}} trailing',
            '{"meta":{"version":2}',
        ];
        foreach ($inputs as $json) {
            try {
                (new LogicalArchiveReader((string)gzencode($json), 5))->scan();
                $this->fail('Expected a structure error for ' . $json);
            } catch (RuntimeException $exception) {
                $this->assertSame(LogicalArchiveReader::STRUCTURE_ERROR, $exception->getMessage(), $json);
            }
        }
    }
}

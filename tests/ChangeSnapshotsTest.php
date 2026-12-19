<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\ChangeSnapshots;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class ChangeSnapshotsTest extends AuditHostTestCase
{
    public function test_round_trip_retains_safe_changes_and_keeps_absent_null_and_empty_distinct(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db): void {
                $changes = new FieldChangeCollection([
                    new FieldChange('created', FieldValue::absent(), FieldValue::present(null)),
                    new FieldChange('removed', FieldValue::present(null), FieldValue::absent()),
                    new FieldChange('score', FieldValue::present(1.0), FieldValue::present(['score' => 2.5, 'tags' => ['open']])),
                    new FieldChange('email', FieldValue::present('[masked]'), FieldValue::present('[masked]'), masked: true),
                ]);

                foreach ([null, new FieldChangeCollection, $changes] as $snapshot) {
                    $row = AuditStorage::row(['changes' => ChangeSnapshots::encode($snapshot)]);
                    $db->table(AuditConnection::TABLE)->insert($row);
                    $stored = $db->table(AuditConnection::TABLE)->where('id', $row['id'])->value('changes');
                    $decoded = ChangeSnapshots::decode($stored)?->jsonSerialize();
                    if ($snapshot === $changes) {
                        self::assertEquals($changes->jsonSerialize(), $decoded);
                        self::assertSame(1.0, $decoded[2]['before']['value']);
                        self::assertSame(2.5, $decoded[2]['after']['value']['score']);
                    } else {
                        self::assertSame($snapshot?->jsonSerialize(), $decoded);
                    }
                    self::assertStringNotContainsString('raw@example.test', (string) $stored);
                }
            });
        });
    }

    #[DataProvider('malformedSnapshots')]
    public function test_invalid_snapshot_cannot_be_returned_as_a_partial_collection(string $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('platform-audit-database::audit.invalid_changes');

        ChangeSnapshots::decode($payload);
    }

    public static function malformedSnapshots(): array
    {
        return [
            'broken JSON' => ['['],
            'wrong root' => ['{}'],
            'wrong mask type' => ['[{"field":"id","before":{"present":false},"after":{"present":true,"value":1},"masked":0}]'],
            'missing present value' => ['[{"field":"id","before":{"present":false},"after":{"present":true},"masked":false}]'],
            'value on absent side' => ['[{"field":"id","before":{"present":false,"value":null},"after":{"present":true,"value":1},"masked":false}]'],
        ];
    }
}

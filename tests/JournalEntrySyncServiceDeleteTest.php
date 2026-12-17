<?php
namespace ExcelleInsights\QuickBooks\Tests;

use PHPUnit\Framework\TestCase;
use ExcelleInsights\QuickBooks\Client\JournalEntryClient;
use ExcelleInsights\QuickBooks\Repositories\QboJournalEntryRepository;
use ExcelleInsights\QuickBooks\Repositories\QboJournalEntryLineRepository;
use ExcelleInsights\QuickBooks\Services\JournalEntrySyncService;

class JournalEntrySyncServiceDeleteTest extends TestCase
{
    private $entries;
    private $lines;
    private $client;
    private JournalEntrySyncService $service;

    protected function setUp(): void
    {
        $this->entries = $this->createMock(QboJournalEntryRepository::class);
        $this->lines   = $this->createMock(QboJournalEntryLineRepository::class);
        $this->client  = $this->createMock(JournalEntryClient::class);
        $this->service = new JournalEntrySyncService($this->entries, $this->lines, $this->client);
    }

    private function rows(array $qboIds): array
    {
        $rows = [];
        foreach ($qboIds as $i => $qboId) {
            $rows[] = (object) ['id' => 100 + $i, 'local_id' => 7, 'qbo_id' => $qboId];
        }
        return $rows;
    }

    public function testDeletesInQboWithCurrentSyncTokenThenRemovesMirrorRows(): void
    {
        $this->entries->method('findAllByLocalId')->with(7)->willReturn($this->rows(['55']));
        $this->client->expects($this->once())->method('getById')->with('55')
            ->willReturn((object) ['JournalEntry' => (object) ['Id' => '55', 'SyncToken' => '3']]);
        $this->client->expects($this->once())->method('delete')->with('55', '3')
            ->willReturn((object) ['JournalEntry' => (object) ['Id' => '55', 'status' => 'Deleted']]);
        $this->lines->expects($this->once())->method('deleteByJournalEntry')->with(100);
        $this->entries->expects($this->once())->method('delete')->with(100);

        $result = $this->service->delete(7);

        $this->assertSame('deleted', $result->status);
    }

    public function testQboFailureLeavesMirrorRowsAndReportsError(): void
    {
        $this->entries->method('findAllByLocalId')->willReturn($this->rows(['55']));
        $this->client->method('getById')
            ->willReturn((object) ['JournalEntry' => (object) ['SyncToken' => '3']]);
        $this->client->method('delete')
            ->willThrowException(new \RuntimeException('QBO API Error (400): {"Error":[{"code":"6000","Message":"A business validation error has occurred"}]}'));
        $this->lines->expects($this->never())->method('deleteByJournalEntry');
        $this->entries->expects($this->never())->method('delete');

        $result = $this->service->delete(7);

        $this->assertSame(['failed', '55'], [$result->status, $result->qbo_id]);
    }

    public function testEntryAlreadyGoneInQboCountsAsDeleted(): void
    {
        $this->entries->method('findAllByLocalId')->willReturn($this->rows(['55']));
        $this->client->method('getById')
            ->willThrowException(new \RuntimeException('QBO API Error (400): {"Error":[{"Message":"Object Not Found","code":"610"}]}'));
        $this->client->expects($this->never())->method('delete');
        $this->entries->expects($this->once())->method('delete')->with(100);

        $result = $this->service->delete(7);

        $this->assertSame(['deleted', ['55']], [$result->status, $result->already_deleted]);
    }

    public function testUnsyncedEntryIsNotSentToQbo(): void
    {
        $this->entries->method('findAllByLocalId')->willReturn($this->rows([null]));
        $this->client->expects($this->never())->method('getById');
        $this->client->expects($this->never())->method('delete');
        $this->entries->expects($this->once())->method('delete')->with(100);

        $result = $this->service->delete(7);

        $this->assertSame('not_synced', $result->status);
    }

    public function testDuplicateMirrorRowsDeleteEachQboIdOnce(): void
    {
        $this->entries->method('findAllByLocalId')->willReturn($this->rows(['55', '55']));
        $this->client->method('getById')
            ->willReturn((object) ['JournalEntry' => (object) ['SyncToken' => '0']]);
        $this->client->expects($this->once())->method('delete')
            ->willReturn((object) ['JournalEntry' => (object) ['status' => 'Deleted']]);
        $this->entries->expects($this->exactly(2))->method('delete');

        $result = $this->service->delete(7);

        $this->assertSame('deleted', $result->status);
    }
}

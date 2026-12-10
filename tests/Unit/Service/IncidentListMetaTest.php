<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\UnprocessableEntityException;
use App\Model\IncidentCriteria;
use App\Repository\IncidentDetailRepositoryInterface;
use App\Repository\IncidentListRepositoryInterface;
use App\Service\IncidentListQuery;
use App\Service\IncidentService;
use App\Service\Upload\UploadService;
use App\Tests\Support\FakeTransactionRunner;
use App\Tests\Support\FakeUploadedFileHandler;
use App\Tests\Support\FixedClock;
use App\Tests\Support\FixedLanguage;
use App\Tests\Support\Fixtures;
use App\Tests\Support\InMemoryArticleRepository;
use App\Tests\Support\InMemoryDriverRepository;
use App\Tests\Support\InMemoryEvidenceRepository;
use App\Tests\Support\InMemoryGrandPrixRepository;
use App\Tests\Support\InMemoryIncidentRepository;
use App\Tests\Support\InMemoryTeamRepository;
use PHPUnit\Framework\TestCase;

/** "meta" of GET /api/incidents carries the same per-status counters as the HTML log. */
final class IncidentListMetaTest extends TestCase
{
    private const COUNTS = ['REPORTED' => 2, 'UNDER_INVESTIGATION' => 1, 'PENALTY_ISSUED' => 3, 'NO_FURTHER_ACTION' => 4];

    /** @var list<IncidentCriteria> criteria handed to countByStatus() */
    private array $countCriteria = [];

    private function service(): IncidentService
    {
        $list = $this->createMock(IncidentListRepositoryInterface::class);
        $list->method('count')->willReturn(3);
        $list->method('findPage')->willReturn([]);
        $list->method('countByStatus')->willReturnCallback(function (IncidentCriteria $criteria): array {
            $this->countCriteria[] = $criteria;

            return self::COUNTS;
        });

        $incidents = new InMemoryIncidentRepository();
        $evidence = new InMemoryEvidenceRepository();

        return new IncidentService(
            $list,
            new InMemoryGrandPrixRepository(Fixtures::grandPrix(1, 57)),
            $this->createStub(IncidentDetailRepositoryInterface::class),
            $incidents,
            new FakeTransactionRunner($incidents, $evidence),
            new InMemoryDriverRepository(Fixtures::driver(10, Fixtures::MERCEDES)),
            new InMemoryArticleRepository(Fixtures::article(1)),
            $evidence,
            new InMemoryTeamRepository(Fixtures::team(Fixtures::MERCEDES)),
            new UploadService(sys_get_temp_dir(), new FakeUploadedFileHandler()),
            new FixedClock(),
            FixedLanguage::translator(),
        );
    }

    public function testMetaKeepsPagingAndAddsStatusCounters(): void
    {
        $meta = $this->service()
            ->list(Fixtures::principal(), IncidentListQuery::fromArray(['status' => 'closed', 'gp' => 'all']))
            ->toApiMeta();

        self::assertSame(1, $meta['page']);
        self::assertSame(3, $meta['total']);
        self::assertSame(self::COUNTS + ['CLOSED' => 7, 'TOTAL' => 10], $meta['counts']);
    }

    public function testCountersUseTheRoleScopeAndGrandPrixOfTheQuery(): void
    {
        $service = $this->service();
        $service->list(Fixtures::principal(Fixtures::MERCEDES), IncidentListQuery::fromArray(['status' => 'reported', 'gp' => '1']));
        $service->list(Fixtures::steward(), IncidentListQuery::fromArray(['gp' => 'all']));

        self::assertSame(Fixtures::MERCEDES, $this->countCriteria[0]->getTeamScope());
        self::assertSame(1, $this->countCriteria[0]->getGrandPrixId());
        self::assertNull($this->countCriteria[1]->getTeamScope());
        self::assertNull($this->countCriteria[1]->getGrandPrixId());
    }

    public function testInvalidStatusFilterIsRejected(): void
    {
        $this->expectException(UnprocessableEntityException::class);

        IncidentListQuery::fromArray(['status' => 'bogus']);
    }
}

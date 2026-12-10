<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\UnprocessableEntityException;
use App\Model\Incident;
use App\Model\IncidentDetail;
use App\Model\IncidentStatus;
use App\Model\InfringementArticle;
use App\Model\PenaltyType;
use App\Repository\IncidentDetailRepositoryInterface;
use App\Repository\InfringementArticleRepositoryInterface;
use App\Service\AdjudicationForm;
use App\Service\AdjudicationService;
use App\Tests\Support\FixedClock;
use App\Tests\Support\Fixtures;
use App\Tests\Support\InMemoryIncidentRepository;
use App\Tests\Support\InMemoryPenaltyRepository;
use PHPUnit\Framework\TestCase;

/** The adjudication form preselects the article cited in the protest. */
final class AdjudicationServiceTest extends TestCase
{
    private const CASE_ID = 42;

    /** @param list<InfringementArticle> $catalogue */
    private function form(int $reportedArticleId, array $catalogue, IncidentStatus $status = IncidentStatus::UNDER_INVESTIGATION): AdjudicationForm
    {
        $incidents = new InMemoryIncidentRepository();
        $incidents->add(new Incident(
            self::CASE_ID, 1, 1, 20, null, $reportedArticleId, 10, 'Opis incydentu wystarczająco długi',
            $status, Fixtures::now(), Fixtures::now(),
        ));

        $details = new class (Fixtures::incidentDetail(self::CASE_ID, $status)) implements IncidentDetailRepositoryInterface {
            public function __construct(private readonly IncidentDetail $detail)
            {
            }

            public function findById(int $id): ?IncidentDetail
            {
                return $id === $this->detail->getId() ? $this->detail : null;
            }
        };

        $articles = new class ($catalogue) implements InfringementArticleRepositoryInterface {
            /** @param list<InfringementArticle> $all */
            public function __construct(private readonly array $all)
            {
            }

            public function findById(int $id): ?InfringementArticle
            {
                foreach ($this->all as $article) {
                    if ($article->getId() === $id) {
                        return $article;
                    }
                }

                return null;
            }

            public function findAll(): array
            {
                return $this->all;
            }
        };

        return (new AdjudicationService($details, $incidents, $articles, new InMemoryPenaltyRepository(new FixedClock())))
            ->formData(self::CASE_ID);
    }

    /** @return list<InfringementArticle> */
    private function catalogue(): array
    {
        return [
            new InfringementArticle(1, '2.1', 'Unsafe release', 'Art. 2.1', PenaltyType::TIME_PENALTY, 5, 1, ''),
            new InfringementArticle(2, '33.4', 'Collision', 'Art. 33.4', PenaltyType::TIME_PENALTY, 10, 2, ''),
            new InfringementArticle(3, '37.5', 'Impeding', 'Art. 37.5', PenaltyType::GRID_DROP, 3, 1, ''),
        ];
    }

    public function testReportedArticleIsPreselectedWithItsPreset(): void
    {
        $form = $this->form(3, $this->catalogue());

        self::assertSame(3, $form->getDefaultArticleId());
        self::assertSame('GRID_DROP:3', $form->getDefaultSanction()->toField());
        self::assertSame(1, $form->getDefaultPoints());
    }

    public function testArticleMissingFromTheCatalogueFallsBackToTheFirstOne(): void
    {
        self::assertSame(1, $this->form(99, $this->catalogue())->getDefaultArticleId());
    }

    public function testEmptyCatalogueHasNoPreselectedArticle(): void
    {
        self::assertNull($this->form(1, [])->getDefaultArticleId());
    }

    public function testCaseNotUnderInvestigationIsRejected(): void
    {
        $this->expectException(UnprocessableEntityException::class);

        $this->form(3, $this->catalogue(), IncidentStatus::REPORTED);
    }
}

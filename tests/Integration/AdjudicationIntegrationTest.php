<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Config;
use App\Core\Database;
use App\Core\SystemClock;
use App\Exception\UnprocessableEntityException;
use App\Model\Role;
use App\Model\User;
use App\Repository\PdoDriverRepository;
use App\Repository\PdoIncidentRepository;
use App\Repository\PdoInfringementArticleRepository;
use App\Repository\PdoPenaltyRepository;
use App\Service\Command\IssuePenaltyCommand;
use App\Service\PenaltyPolicy;
use App\Service\PenaltyService;
use App\Tests\Support\FakeLogger;
use App\Tests\Support\FakeMailer;
use PHPUnit\Framework\TestCase;

/**
 * Adjudication against a real PostgreSQL: real repositories, real transaction, real db/schema.sql.
 *
 * Every test builds its own throw-away schema and drops it afterwards, so the application data in
 * "public" is never read or changed. Skipped when no database is configured (DB_HOST unset).
 */
final class AdjudicationIntegrationTest extends TestCase
{
    private const REASON = 'Car 1 left no space on the exit of the corner and forced the other car off.';

    private Config $config;
    private ?Database $db = null;
    private string $schema;
    private FakeMailer $mailer;

    private int $stewardId;
    private int $principalId;
    private int $driverId;
    private int $articleId;
    private int $grandPrixId;

    protected function setUp(): void
    {
        $this->config = Config::fromEnvironment();
        if ($this->config->get('DB_HOST') === null) {
            self::markTestSkipped('Integration tests need PostgreSQL: run them in the php container (DB_HOST is unset).');
        }

        $this->schema = 'it_' . bin2hex(random_bytes(8));
        $this->db = new Database($this->config);
        $this->db->pdo()->exec("CREATE SCHEMA {$this->schema}");
        $this->db->pdo()->exec("SET search_path TO {$this->schema}");
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql'));

        $this->mailer = new FakeMailer();
        $this->seed();
    }

    protected function tearDown(): void
    {
        if ($this->db === null) {
            return;
        }
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        $this->db->pdo()->exec("DROP SCHEMA {$this->schema} CASCADE");
        $this->db = null;
    }

    public function testRulingCommitsPenaltyStatusAndSuspensionTogether(): void
    {
        // 9 active points + 3 from this ruling = the limit of 12; the lapsed penalty must not count.
        $this->givenPastPenalty(points: 3, daysAgo: 30);
        $this->givenPastPenalty(points: 3, daysAgo: 60);
        $this->givenPastPenalty(points: 3, daysAgo: 90);
        $this->givenPastPenalty(points: 3, daysAgo: 400);
        $incidentId = $this->givenIncident('UNDER_INVESTIGATION');

        $outcome = $this->service()->issuePenalty($this->command($incidentId), $this->steward());

        $other = $this->secondConnection();
        $penalty = $other->run('SELECT * FROM penalties WHERE incident_id = :id', ['id' => $incidentId])->fetch();
        self::assertNotFalse($penalty, 'the penalty must be visible to other connections after commit');
        self::assertSame('TIME_PENALTY', $penalty['penalty_type']);
        self::assertSame(5, $penalty['sanction_value']);
        self::assertSame(3, $penalty['points_added']);
        self::assertSame($this->stewardId, $penalty['steward_id']);
        self::assertSame('PENALTY_ISSUED', $this->incidentStatus($other, $incidentId));
        self::assertTrue($this->isSuspended($other));
        self::assertSame(
            12,
            $other->run('SELECT active_points FROM v_super_licence_standings WHERE driver_id = :id', ['id' => $this->driverId])->fetchColumn()
        );
        self::assertCount(1, $this->mailer->sent);
    }

    public function testFailureAfterTheFirstWritesRollsEverythingBack(): void
    {
        $this->givenPastPenalty(points: 3, daysAgo: 30);
        $this->givenPastPenalty(points: 3, daysAgo: 60);
        $this->givenPastPenalty(points: 3, daysAgo: 90);
        $incidentId = $this->givenIncident('UNDER_INVESTIGATION');
        // The suspension is the last write of the transaction: make the database refuse it.
        $this->db->pdo()->exec(
            "CREATE FUNCTION refuse_update() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'forced failure'; END; \$\$ LANGUAGE plpgsql;
             CREATE TRIGGER trg_refuse BEFORE UPDATE ON drivers FOR EACH ROW EXECUTE FUNCTION refuse_update();"
        );

        try {
            $this->service()->issuePenalty($this->command($incidentId), $this->steward());
            self::fail('the ruling should have failed');
        } catch (\PDOException $e) {
            self::assertStringContainsString('forced failure', $e->getMessage());
        }

        $other = $this->secondConnection();
        self::assertSame(0, $this->penaltyCount($other, $incidentId));
        self::assertSame('UNDER_INVESTIGATION', $this->incidentStatus($other, $incidentId));
        self::assertFalse($this->isSuspended($other));
        self::assertSame([], $this->mailer->sent);
    }

    public function testSecondRulingOnTheSameCaseIsRejected(): void
    {
        $incidentId = $this->givenIncident('UNDER_INVESTIGATION');
        $this->service()->issuePenalty($this->command($incidentId), $this->steward());

        try {
            $this->service()->issuePenalty($this->command($incidentId), $this->steward());
            self::fail('a closed case must not be ruled again');
        } catch (UnprocessableEntityException) {
            self::assertFalse($this->db->pdo()->inTransaction());
        }

        self::assertSame(1, $this->penaltyCount($this->secondConnection(), $incidentId));
        self::assertCount(1, $this->mailer->sent);
    }

    private function service(): PenaltyService
    {
        return new PenaltyService(
            new PdoIncidentRepository($this->db),
            new PdoDriverRepository($this->db),
            new PdoPenaltyRepository($this->db),
            new PdoInfringementArticleRepository($this->db),
            $this->db,
            new PenaltyPolicy(),
            $this->mailer,
            new FakeLogger(),
            new SystemClock(),
        );
    }

    private function command(int $incidentId): IssuePenaltyCommand
    {
        return new IssuePenaltyCommand($incidentId, $this->articleId, 'TIME_PENALTY:5', 3, self::REASON, true);
    }

    private function steward(): User
    {
        return new User($this->stewardId, 'steward@test.local', 'unused', Role::FIA_STEWARD, null, 'Test', 'Steward', new \DateTimeImmutable());
    }

    private function seed(): void
    {
        $teamId = $this->insert("INSERT INTO teams (name, license_country) VALUES ('Team A', 'GBR')");
        $rivalId = $this->insert("INSERT INTO teams (name, license_country) VALUES ('Team B', 'GER')");
        $this->principalId = $this->insert(
            'INSERT INTO users (email, password_hash, role, team_id, first_name, last_name) '
            . "VALUES ('principal@test.local', 'unused', 'TEAM_PRINCIPAL', :team, 'Test', 'Principal')",
            ['team' => $rivalId]
        );
        $this->stewardId = $this->insert(
            'INSERT INTO users (email, password_hash, role, first_name, last_name) '
            . "VALUES ('steward@test.local', 'unused', 'FIA_STEWARD', 'Test', 'Steward')"
        );
        $this->driverId = $this->insert(
            "INSERT INTO drivers (team_id, first_name, last_name, code, race_number) VALUES (:team, 'Test', 'Driver', 'TST', 1)",
            ['team' => $teamId]
        );
        $this->grandPrixId = $this->insert(
            'INSERT INTO grands_prix (name, circuit_name, country, season_year, round_number, race_date, total_laps) '
            . "VALUES ('Test Grand Prix', 'Test Circuit', 'Testland', 2026, 1, '2026-03-01', 57)"
        );
        $this->articleId = $this->insert(
            'INSERT INTO infringement_articles (code, title, reference, default_penalty_type, default_sanction_value, default_points, precedent_wording) '
            . "VALUES ('TEST-1', 'Causing a collision', 'Appendix L', 'TIME_PENALTY', 5, 2, 'Precedent wording.')"
        );
    }

    private function givenIncident(string $status): int
    {
        return $this->insert(
            'INSERT INTO incidents (grand_prix_id, reporting_user_id, accused_driver_id, infringement_article_id, lap_number, description, status) '
            . "VALUES (:gp, :reporter, :driver, :article, 10, 'Contact in turn one, car forced off the track.', :status)",
            [
                'gp' => $this->grandPrixId,
                'reporter' => $this->principalId,
                'driver' => $this->driverId,
                'article' => $this->articleId,
                'status' => $status,
            ]
        );
    }

    /** A ruled case from the past; it expires 365 days after it was issued. */
    private function givenPastPenalty(int $points, int $daysAgo): void
    {
        $this->insert(
            'INSERT INTO penalties (incident_id, driver_id, steward_id, article_id, penalty_type, points_added, reason, issued_at, expires_at) '
            . "VALUES (:incident, :driver, :steward, :article, 'REPRIMAND', :points, 'Earlier ruling.', "
            . 'now() - make_interval(days => :issued), now() - make_interval(days => :expired))',
            [
                'incident' => $this->givenIncident('PENALTY_ISSUED'),
                'driver' => $this->driverId,
                'steward' => $this->stewardId,
                'article' => $this->articleId,
                'points' => $points,
                'issued' => $daysAgo,
                'expired' => $daysAgo - PenaltyPolicy::EXPIRY_DAYS,
            ]
        );
    }

    /** @param array<string, scalar|null> $params */
    private function insert(string $sql, array $params = []): int
    {
        return (int) $this->db->run($sql . ' RETURNING id', $params)->fetchColumn();
    }

    /** A separate session sees only what has really been committed. */
    private function secondConnection(): Database
    {
        $other = new Database($this->config);
        $other->pdo()->exec("SET search_path TO {$this->schema}");

        return $other;
    }

    private function incidentStatus(Database $db, int $incidentId): string
    {
        return (string) $db->run('SELECT status FROM incidents WHERE id = :id', ['id' => $incidentId])->fetchColumn();
    }

    private function penaltyCount(Database $db, int $incidentId): int
    {
        return (int) $db->run('SELECT count(*) FROM penalties WHERE incident_id = :id', ['id' => $incidentId])->fetchColumn();
    }

    private function isSuspended(Database $db): bool
    {
        return (bool) $db->run('SELECT is_suspended FROM drivers WHERE id = :id', ['id' => $this->driverId])->fetchColumn();
    }
}

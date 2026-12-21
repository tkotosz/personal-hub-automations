<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Turnout\Http\Respond;
use Turnout\Http\Routing\Matched;
use Turnout\Http\Routing\Route;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

/**
 * GET /metrics (personal-hub contract): Prometheus text, metric names `automations_…`, read from
 * the database at each scrape: the events waiting in the outbox (an outbox that does not drain
 * means the worker or the broker is down), the rules (on, off, paused) and the runs by status
 * (failed runs in the last day; runs due and not taken up mean the worker is stuck).
 */
final readonly class MetricsEndpoint
{
    public function __construct(private PDO $pdo, private Respond $respond)
    {
    }

    /** @return Pipeline<ServerRequestInterface, ResponseInterface, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(ServerRequestInterface::class, 'Metrics endpoint')
            ->pipe(Route::get('/metrics'))
            ->pipe(fn (Matched $matched): ResponseInterface => $this->respond
                ->text(200, $this->text())
                ->withHeader('content-type', 'text/plain; version=0.0.4; charset=utf-8'));
    }

    private function text(): string
    {
        $lines = [
            '# HELP automations_outbox_pending Events recorded and not yet sent to the broker.',
            '# TYPE automations_outbox_pending gauge',
            'automations_outbox_pending ' . $this->count('SELECT COUNT(*) FROM outbox'),
            '# HELP automations_rules Rules, by state.',
            '# TYPE automations_rules gauge',
            'automations_rules{state="enabled"} ' . $this->count('SELECT COUNT(*) FROM rules WHERE enabled'),
            'automations_rules{state="disabled"} '
            . $this->count('SELECT COUNT(*) FROM rules WHERE NOT enabled AND paused_reason IS NULL'),
            'automations_rules{state="paused"} '
            . $this->count('SELECT COUNT(*) FROM rules WHERE NOT enabled AND paused_reason IS NOT NULL'),
            '# HELP automations_runs Runs kept (30 days after they end), by status.',
            '# TYPE automations_runs gauge',
        ];
        foreach (
            ['UNCERTAIN', 'RUNNING', 'WAITING', 'SUCCEEDED', 'STOPPED',
            'FAILED', 'CANCELLED', 'TIMED_OUT'] as $status
        ) {
            $lines[] = 'automations_runs{status="' . $status . '"} '
                . $this->count("SELECT COUNT(*) FROM runs WHERE status = '$status'");
        }

        $beat = $this->count("SELECT due FROM work WHERE id='worker'");
        $oldest = $this->count("SELECT min(due) FROM work WHERE kind <> 'heartbeat'");
        $lines[] = 'automations_worker_last_round_seconds ' . $beat;
        $lines[] = 'automations_worker_healthy ' . ($beat > time() - 180 ? 1 : 0);
        $lines[] = 'automations_oldest_overdue_seconds ' . ($oldest === 0 ? 0 : max(0, time() - $oldest));
        $lines[] = 'automations_schedule_warnings '
            . $this->count("SELECT count(*) FROM work WHERE warning IS NOT NULL");
        $lines[] = 'automations_retries_pending ' . $this->count(
            "SELECT count(*) FROM runs WHERE status='WAITING' AND dispatch IS NULL AND "
            . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? "steps::jsonb->-1->>'kind'='call'"
            : "json_extract(steps,'$[#-1].kind')='call'")
        );
        return implode("\n", $lines) . "\n";
    }

    private function count(string $sql): int
    {
        $count = $this->pdo->query($sql);

        return $count === false ? 0 : (int) $count->fetchColumn();
    }
}

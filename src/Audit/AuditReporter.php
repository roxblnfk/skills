<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use Composer\IO\IOInterface;
use LLM\Skills\Validation\Severity;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Prints audit outcomes: blocked and unaudited skills and failed steps always, every
 * verdict and finding under `-v`.
 *
 * @internal
 */
final class AuditReporter
{
    /**
     * The gate of a sync: a blocked skill is reported as not installed.
     */
    public function report(IOInterface $io, AuditGateResult $result): void
    {
        foreach ($result->warnings as $warning) {
            $io->writeError('<warning>[audit] ' . OutputFormatter::escape($warning) . '</warning>');
        }
        foreach ($result->outcomes as $outcome) {
            $this->outcome($io, $outcome, blockedNote: 'not installed; an existing copy is kept');
        }
    }

    /**
     * @param bool $listAll print passed and excluded skills and their findings without `-v`,
     *        as `skills:audit` does
     * @param string|null $blockedNote appended to the line of a blocked skill
     */
    public function outcome(IOInterface $io, AuditOutcome $outcome, bool $listAll = false, ?string $blockedNote = null): void
    {
        $detail = $listAll ? IOInterface::NORMAL : IOInterface::VERBOSE;
        $label = OutputFormatter::escape($outcome->subject->label());
        foreach ($outcome->failures as $failure) {
            $io->writeError(\sprintf(
                '<warning>[audit] %s: step "%s" failed after %d attempt(s): %s</warning>',
                $label,
                $failure->auditor,
                $failure->attempts,
                OutputFormatter::escape($failure->reason),
            ));
        }
        foreach ($outcome->deferred as $step) {
            $io->writeError(
                \sprintf('[audit] %s: step "%s" skipped in CI (set "run-in-ci" to run it)', $label, $step),
                true,
                IOInterface::VERBOSE,
            );
        }

        switch ($outcome->status) {
            case OutcomeStatus::Blocked:
                $io->writeError(\sprintf(
                    '<error>[audit-blocked] %s: %s%s</error>',
                    $label,
                    OutputFormatter::escape(\implode('; ', $outcome->blockReasons)),
                    $blockedNote !== null ? ' — ' . $blockedNote : '',
                ));
                $this->findings($io, $outcome, IOInterface::NORMAL);
                break;
            case OutcomeStatus::Unaudited:
                $io->writeError(\sprintf(
                    '<warning>[audit] %s: not audited — no step gave a verdict; installed anyway</warning>',
                    $label,
                ));
                break;
            case OutcomeStatus::Excluded:
                $io->writeError(\sprintf('[audit] %s: excluded from audit', $label), true, $detail);
                break;
            case OutcomeStatus::Passed:
                $io->writeError(\sprintf('<info>[audit] %s: passed</info> (%s)', $label, $this->verdicts($outcome)), true, $detail);
                $this->findings($io, $outcome, $detail);
                break;
        }
    }

    private function verdicts(AuditOutcome $outcome): string
    {
        return \implode(', ', \array_map(
            static fn(AuditVerdict $v): string => $v->auditor . ': ' . $v->status->value
                . (\in_array($v->auditor, $outcome->cached, true) ? ' [cached]' : ''),
            $outcome->verdicts,
        ));
    }

    /**
     * @param IOInterface::* $verbosity
     */
    private function findings(IOInterface $io, AuditOutcome $outcome, int $verbosity): void
    {
        foreach ($outcome->verdicts as $verdict) {
            foreach ($verdict->findings as $finding) {
                // Info findings are notes for a reviewer; they only show when asked for.
                $level = $finding->severity === Severity::Info ? IOInterface::VERY_VERBOSE : $verbosity;
                $location = $finding->location();
                $io->writeError(\sprintf(
                    '  %s %s%s: %s [%s]',
                    $finding->severity->value,
                    $verdict->auditor,
                    $location !== null ? ' ' . OutputFormatter::escape($location) : '',
                    OutputFormatter::escape($finding->message),
                    $finding->code,
                ), true, $level);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace LLM\Skills\Console;

use LLM\Skills\Config\AuditOnly;
use LLM\Skills\Config\SyncOptions;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Arguments and options of the audit command, shared by the Composer plugin
 * (`skills:audit`) and the standalone binary (`audit`).
 *
 * The command selects skills exactly as `update` does — same package filter,
 * trust and discovery options — and audits them instead of writing them.
 *
 * @internal
 */
final class AuditCliDefinition
{
    public const DESCRIPTION = 'Audit the skills an update would install, without installing them';

    /**
     * @param non-empty-string $name
     * @param list<non-empty-string> $aliases
     * @param bool $discoveryShortFlag see {@see SyncCliDefinition::apply()}
     */
    public static function apply(
        Command $command,
        string $name,
        array $aliases = [],
        bool $discoveryShortFlag = true,
    ): void {
        $command
            ->setName($name)
            ->setAliases($aliases)
            ->setDescription(self::DESCRIPTION)
            ->setHelp(
                'Runs the audit steps of skills.json "audit" over every skill an update would '
                . "install and reports each verdict. Verdicts are stored in the audit cache, so the\n"
                . 'next update reuses them. Without an "audit" block the built-in rules run alone. '
                . 'Exits 1 when a skill is blocked.',
            )
            ->addArgument(
                'packages',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Restrict the audit to matching packages (exact "vendor/pkg" or wildcard "vendor/*").',
            )
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED,
                'Directory of the installed skills. Overrides the configured target.',
            )
            ->addOption(
                'trust',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Trust an additional package or vendor for this run only (repeatable).',
            )
            ->addOption(
                'changed',
                null,
                InputOption::VALUE_NONE,
                'Audit only skills that differ from their installed copy, as an update does.',
            )
            ->addOption(
                'installed',
                null,
                InputOption::VALUE_NONE,
                'Audit the skills installed in the target instead of the donors\' copies.',
            )
            ->addOption(
                'no-cache',
                null,
                InputOption::VALUE_NONE,
                'Run every step again instead of reusing cached verdicts; the fresh verdicts '
                . 'replace the cached ones.',
            )
            ->addOption(
                'discovery',
                $discoveryShortFlag ? 'd' : null,
                InputOption::VALUE_NONE,
                'Include packages that do not declare extra.skills but ship a skills/ directory.',
            )
            ->addOption(
                'no-discovery',
                null,
                InputOption::VALUE_NONE,
                'Consider only packages that declare extra.skills.',
            )
            ->addOption(
                'from',
                null,
                InputOption::VALUE_REQUIRED,
                'Scope the audit to donors from a single provider, e.g. "composer" or "github".',
            );
    }

    /**
     * @throws \InvalidArgumentException when a `packages` or `--trust` pattern is malformed
     */
    public static function buildOptions(InputInterface $input): SyncOptions
    {
        $sync = SyncCliDefinition::buildOptions($input);
        if ($input->getOption('changed') && $input->getOption('installed')) {
            throw new \InvalidArgumentException('--changed and --installed cannot be combined');
        }

        return new SyncOptions(
            packageFilters: $sync->packageFilters,
            extraTrusted: $sync->extraTrusted,
            targetOverride: $sync->targetOverride,
            interactive: $sync->interactive,
            discovery: $sync->discovery,
            autoMigrate: false,
            fromFilter: $sync->fromFilter,
            auditOnly: new AuditOnly(
                changedOnly: (bool) $input->getOption('changed'),
                installed: (bool) $input->getOption('installed'),
                noCache: (bool) $input->getOption('no-cache'),
            ),
        );
    }
}

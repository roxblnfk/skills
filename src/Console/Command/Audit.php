<?php

declare(strict_types=1);

namespace LLM\Skills\Console\Command;

use Composer\IO\ConsoleIO;
use Internal\Path;
use LLM\Skills\Composer\ComposerJsonExtraReader;
use LLM\Skills\Console\AuditCliDefinition;
use LLM\Skills\Discovery\Provider\DonorProviderBuilder;
use LLM\Skills\Sync\SyncRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Standalone `audit` for the `bin/skills` binary; Composer is bootstrapped as
 * {@see Sync} does.
 *
 * @internal
 */
final class Audit extends Command
{
    #[\Override]
    protected function configure(): void
    {
        AuditCliDefinition::apply($this, 'audit');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new ConsoleIO($input, $output, new HelperSet([new QuestionHelper()]));
        try {
            $options = AuditCliDefinition::buildOptions($input);
        } catch (\InvalidArgumentException $e) {
            $io->writeError('<error>[llm/skills] ' . $e->getMessage() . '</error>');

            return self::INVALID;
        }

        $projectRoot = Path::create(\getcwd() ?: '.');
        $composer = Sync::tryBootstrapComposer($io);
        /** @var mixed $extra */
        $extra = $composer !== null
            ? $composer->getPackage()->getExtra()
            : (new ComposerJsonExtraReader())->read($projectRoot, $io);
        $provider = (new DonorProviderBuilder())->build($projectRoot, $composer, $extra);

        return (new SyncRunner())->run($projectRoot, $provider, $extra, $io, $options);
    }
}

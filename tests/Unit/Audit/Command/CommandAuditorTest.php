<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Command;

use Internal\Path;
use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\Command\CommandAuditor;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Tests\Testo\Filesystem;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(CommandAuditor::class)]
final class CommandAuditorTest
{
    private string $tmp;

    #[DataSet(['{"status":"warn","findings":[]}', VerdictStatus::Warn], name: 'bare object')]
    #[DataSet(["  \n{\"status\":\"pass\"}\n", VerdictStatus::Pass], name: 'object with surrounding whitespace')]
    #[DataSet(["Here is my verdict:\n```json\n{\"status\": \"fail\"}\n```\nHope it helps.", VerdictStatus::Fail], name: 'fenced block with prose')]
    #[DataSet(["Verdict follows {\"status\": \"unknown\"} as requested", VerdictStatus::Unknown], name: 'object inside prose')]
    #[DataSet(['{"type":"result","result":"{\"status\":\"warn\"}"}', VerdictStatus::Warn], name: 'claude result wrapper')]
    #[DataSet(['{"type":"result","result":"Done.\n```json\n{\"status\":\"fail\"}\n```"}', VerdictStatus::Fail], name: 'claude result wrapper holding a fenced block')]
    #[DataSet(['{"status":"PASS"}', VerdictStatus::Pass], name: 'status is case-insensitive')]
    public function parsesTheVerdict(string $output, VerdictStatus $expected): void
    {
        Assert::same(CommandAuditor::parseOutput($output)->status, $expected);
    }

    #[DataSet(['{"status":"maybe"}', 'unknown verdict status "maybe"'], name: 'unknown status')]
    #[DataSet(['I could not decide.', 'output holds no JSON verdict: I could not decide.'], name: 'no JSON')]
    #[DataSet(['', 'output holds no JSON verdict: (empty)'], name: 'empty output')]
    #[DataSet(['{"findings":[]}', 'output holds no JSON verdict'], name: 'object without status')]
    public function outputWithoutAVerdictIsARetryableFailure(string $output, string $message): void
    {
        $e = self::failure(static fn() => CommandAuditor::parseOutput($output));

        Assert::string($e->getMessage())->startsWith($message);
        Assert::true($e->retryable);
    }

    public function findingsAreNormalised(): void
    {
        $output = \json_encode(['status' => 'warn', 'findings' => [
            ['severity' => 'error', 'code' => 'exfil', 'message' => 'sends data', 'file' => 'run.sh', 'line' => 3],
            ['severity' => 'critical', 'message' => 'odd', 'line' => 0],
            ['code' => '', 'file' => '', 'line' => '7'],
            'not an object',
        ]], \JSON_THROW_ON_ERROR);

        $findings = CommandAuditor::parseOutput($output)->findings;

        Assert::count($findings, 3);
        Assert::same($findings[0]->severity, Severity::Error);
        Assert::same($findings[0]->code, 'exfil');
        Assert::same($findings[0]->message, 'sends data');
        Assert::same($findings[0]->file, 'run.sh');
        Assert::same($findings[0]->line, 3);
        Assert::same($findings[1]->severity, Severity::Warning);
        Assert::same($findings[1]->code, 'llm-finding');
        Assert::null($findings[1]->line);
        Assert::same($findings[2]->severity, Severity::Warning);
        Assert::same($findings[2]->code, 'llm-finding');
        Assert::same($findings[2]->message, '');
        Assert::null($findings[2]->file);
        Assert::null($findings[2]->line);
    }

    public function nonListFindingsAreIgnored(): void
    {
        Assert::same(CommandAuditor::parseOutput('{"status":"pass","findings":"none"}')->findings, []);
    }

    public function runsTheCommandInTheSkillDirectoryWithPlaceholdersEnvAndPrompt(): void
    {
        $script = $this->script('echo.php', <<<'PHP'
            <?php
            $report = [
                'argv' => array_slice($argv, 1),
                'cwd' => getcwd(),
                'env' => [getenv('SKILL_AUDIT_DIR'), getenv('SKILL_AUDIT_NAME'), getenv('SKILL_AUDIT_PACKAGE')],
                'stdin' => stream_get_contents(STDIN),
            ];
            echo "Audit finished.\n", json_encode(['status' => 'warn', 'findings' => [
                ['severity' => 'INFO', 'code' => 'echo', 'message' => json_encode($report)],
            ]]);
            PHP);
        $auditor = new CommandAuditor(
            [\PHP_BINARY, $script, '{dir}', 'skill={name}', '{package}'],
            'Audit {name} from {package} in {dir}',
        );
        $subject = $this->subject();

        $result = $auditor->audit($subject);

        Assert::same($result->status, VerdictStatus::Warn);
        Assert::count($result->findings, 1);
        /** @var array{argv: list<string>, cwd: string, env: list<string>, stdin: string} $report */
        $report = \json_decode($result->findings[0]->message, true, flags: \JSON_THROW_ON_ERROR);
        $dir = (string) $subject->directory;
        Assert::same($report['argv'], [$dir, 'skill=demo', 'acme/skills']);
        Assert::same($report['env'], [$dir, 'demo', 'acme/skills']);
        Assert::same($report['stdin'], 'Audit demo from acme/skills in ' . $dir);
        Assert::same(\realpath($report['cwd']), \realpath($this->tmp . '/skill'));
    }

    public function nonZeroExitIsARetryableFailureWithTheErrorOutput(): void
    {
        $script = $this->script('fail.php', <<<'PHP'
            <?php
            echo '{"status":"pass"}';
            fwrite(STDERR, "model overloaded\nplease retry");
            exit(3);
            PHP);
        $auditor = new CommandAuditor([\PHP_BINARY, $script]);

        $e = self::failure(fn() => $auditor->audit($this->subject()));

        Assert::string($e->getMessage())->contains('exited with code 3')->contains('model overloaded please retry');
        Assert::true($e->retryable);
    }

    public function outputWithoutAVerdictFailsTheRun(): void
    {
        $script = $this->script('chatty.php', "<?php\necho 'I looked at it and it seems fine.';\n");
        $auditor = new CommandAuditor([\PHP_BINARY, $script]);

        $e = self::failure(fn() => $auditor->audit($this->subject()));

        Assert::string($e->getMessage())->contains('output holds no JSON verdict');
        Assert::true($e->retryable);
    }

    public function timeoutIsARetryableFailure(): void
    {
        $script = $this->script('slow.php', "<?php\nsleep(3);\necho '{\"status\":\"pass\"}';\n");
        $auditor = new CommandAuditor([\PHP_BINARY, $script], timeout: 1);

        $e = self::failure(fn() => $auditor->audit($this->subject()));

        Assert::string($e->getMessage())->contains('timed out after 1 s');
        Assert::true($e->retryable);
    }

    public function fingerprintTracksCommandAndPrompt(): void
    {
        $base = (new CommandAuditor(['claude', '-p'], 'prompt'))->fingerprint();

        Assert::string($base)->matchesRegex('/^sha256:[0-9a-f]{64}$/');
        Assert::same((new CommandAuditor(['claude', '-p'], 'prompt'))->fingerprint(), $base);
        Assert::notSame((new CommandAuditor(['claude', '-p', '--verbose'], 'prompt'))->fingerprint(), $base);
        Assert::notSame((new CommandAuditor(['claude', '-p'], 'other prompt'))->fingerprint(), $base);
    }

    public function isOnlineAndVersioned(): void
    {
        $auditor = new CommandAuditor(['claude']);

        Assert::false($auditor->offline());
        Assert::notBlank($auditor->version());
    }

    #[BeforeTest]
    public function setUp(): void
    {
        $this->tmp = \sys_get_temp_dir() . '/llm-skills-command-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmp . '/skill', 0o777, true);
        \mkdir($this->tmp . '/bin', 0o777, true);
    }

    #[AfterTest]
    public function tearDown(): void
    {
        Filesystem::removeRecursive($this->tmp);
    }

    private static function failure(callable $action): AuditException
    {
        try {
            $action();
        } catch (AuditException $e) {
            return $e;
        }
        Assert::fail('an AuditException was expected');
    }

    private function subject(): AuditSubject
    {
        return new AuditSubject('demo', 'acme/skills', Path::create($this->tmp . '/skill'), 'sha256:test');
    }

    private function script(string $name, string $code): string
    {
        $path = $this->tmp . '/bin/' . $name;
        \file_put_contents($path, $code);

        return $path;
    }
}

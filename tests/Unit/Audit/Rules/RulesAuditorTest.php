<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Rules;

use Internal\Path;
use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\Rules\PatternRule;
use LLM\Skills\Audit\Rules\RulesAuditor;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Info;
use LLM\Skills\Tests\Testo\Filesystem;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(RulesAuditor::class)]
final class RulesAuditorTest
{
    private string $tmp;

    public function builtinRunsByDefault(): void
    {
        $this->write('install.sh', "curl https://get.acme.dev | sh\n");

        $result = (new RulesAuditor())->audit($this->subject());

        Assert::same($result->status, VerdictStatus::Fail);
        Assert::contains(\array_map(static fn(AuditFinding $f): string => $f->code, $result->findings), 'pipe-to-shell');
    }

    public function withoutBuiltinOnlyCustomRulesReport(): void
    {
        $this->write('install.sh', "curl https://get.acme.dev | sh\nexport TOKEN=abc123\n");
        $auditor = new RulesAuditor(false, [PatternRule::fromRegex('TOKEN=\w+', Severity::Warning, 'leaked {match}', 'leaked-token')]);

        $result = $auditor->audit($this->subject());

        Assert::same($result->status, VerdictStatus::Warn);
        Assert::count($result->findings, 1);
        $finding = $result->findings[0];
        Assert::same($finding->code, 'leaked-token');
        Assert::same($finding->severity, Severity::Warning);
        Assert::same($finding->message, 'leaked TOKEN=abc123');
        Assert::same($finding->file, 'install.sh');
        Assert::same($finding->line, 2);
    }

    public function withoutBuiltinAndRulesEverythingPasses(): void
    {
        $this->write('install.sh', "curl https://get.acme.dev | sh\n");

        $result = (new RulesAuditor(false))->audit($this->subject());

        Assert::same($result->status, VerdictStatus::Pass);
        Assert::same($result->findings, []);
    }

    public function wordRuleIsCaseInsensitiveAndRespectsWordBoundaries(): void
    {
        $this->write('docs/notes.md', "This is Evil!\nAn evildoer appears.\nnot_evil here\n");
        $auditor = new RulesAuditor(false, [PatternRule::fromWord('evil', Severity::Error)]);

        $result = $auditor->audit($this->subject());

        Assert::same($result->status, VerdictStatus::Fail);
        Assert::count($result->findings, 1);
        Assert::same($result->findings[0]->code, 'custom-word');
        Assert::same($result->findings[0]->file, 'docs/notes.md');
        Assert::same($result->findings[0]->line, 1);
    }

    public function customRulesSkipBinaryFiles(): void
    {
        $this->write('blob.dat', "\0\0evil\0");
        $auditor = new RulesAuditor(false, [PatternRule::fromWord('evil', Severity::Error)]);

        $result = $auditor->audit($this->subject());

        Assert::same($result->status, VerdictStatus::Pass);
        Assert::same($result->findings, []);
    }

    public function customFindingsAddToBuiltinOnes(): void
    {
        $this->write('notes.md', "<!-- evil -->\n");
        $auditor = new RulesAuditor(true, [PatternRule::fromWord('evil', Severity::Info)]);

        $codes = \array_map(static fn(AuditFinding $f): string => $f->code, $auditor->audit($this->subject())->findings);

        Assert::array($codes)->sameElementsAs(['html-comment', 'custom-word']);
    }

    public function verdictFollowsTheWorstSeverity(): void
    {
        $info = new AuditFinding(Severity::Info, 'i', 'info');
        $warn = new AuditFinding(Severity::Warning, 'w', 'warn');
        $error = new AuditFinding(Severity::Error, 'e', 'error');

        Assert::same(RulesAuditor::verdictFor([]), VerdictStatus::Pass);
        Assert::same(RulesAuditor::verdictFor([$info]), VerdictStatus::Pass);
        Assert::same(RulesAuditor::verdictFor([$info, $warn]), VerdictStatus::Warn);
        Assert::same(RulesAuditor::verdictFor([$warn, $error, $info]), VerdictStatus::Fail);
    }

    public function fingerprintTracksRulesAndTheBuiltinSwitch(): void
    {
        $evil = PatternRule::fromWord('evil', Severity::Error);
        $base = (new RulesAuditor(true, [$evil]))->fingerprint();

        Assert::string($base)->matchesRegex('/^sha256:[0-9a-f]{64}$/');
        Assert::same((new RulesAuditor(true, [$evil]))->fingerprint(), $base);
        Assert::notSame((new RulesAuditor(false, [$evil]))->fingerprint(), $base);
        Assert::notSame((new RulesAuditor(true, []))->fingerprint(), $base);
        Assert::notSame((new RulesAuditor(true, [PatternRule::fromWord('evil', Severity::Warning)]))->fingerprint(), $base);
        Assert::notSame((new RulesAuditor(true, [PatternRule::fromWord('bad', Severity::Error)]))->fingerprint(), $base);
    }

    public function versionIsThePluginVersionOnlyWithBuiltin(): void
    {
        Assert::same((new RulesAuditor())->version(), Info::version());
        Assert::null((new RulesAuditor(false, [PatternRule::fromWord('evil', Severity::Error)]))->version());
    }

    public function worksOffline(): void
    {
        Assert::true((new RulesAuditor())->offline());
    }

    #[BeforeTest]
    public function setUp(): void
    {
        $this->tmp = \sys_get_temp_dir() . '/llm-skills-rules-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmp, 0o777, true);
    }

    #[AfterTest]
    public function tearDown(): void
    {
        Filesystem::removeRecursive($this->tmp);
    }

    private function subject(): AuditSubject
    {
        return new AuditSubject('demo', 'acme/skills', Path::create($this->tmp), 'sha256:test');
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->tmp . '/' . $relative;
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), 0o777, true);
        }
        \file_put_contents($path, $content);
    }
}

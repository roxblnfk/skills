<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Config;

use Internal\Path;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Audit\Config\ExcludeRule;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(ExcludeRule::class)]
#[Covers(AuditConfig::class)]
final class ExcludeRuleTest
{
    #[DataSet(['acme/skills', 'acme/skills', true], 'exact name')]
    #[DataSet(['acme/skills', 'acme/skills-extra', false], 'prefix is not a match')]
    #[DataSet(['acme/*', 'acme/skills', true], 'vendor glob')]
    #[DataSet(['acme/*', 'other/skills', false], 'other vendor')]
    #[DataSet(['*', 'anything/at-all', true], 'lone star')]
    #[DataSet(['*/skills', 'acme/skills', true], 'leading star')]
    #[DataSet(['a*e/s*s', 'acme/skills', true], 'several stars')]
    #[DataSet(['acme/sk?lls', 'acme/skills', false], 'question mark is literal')]
    #[DataSet(['acme/sk?lls', 'acme/sk?lls', true], 'question mark matches itself')]
    #[DataSet(['acme/sk.lls', 'acme/skills', false], 'dot is literal')]
    #[DataSet(['acme/[s]kills', 'acme/skills', false], 'brackets are literal')]
    #[DataSet(['~acme~', '~acme~', true], 'regex delimiter is literal')]
    public function matchesThePackageGlob(string $pattern, string $package, bool $expected): void
    {
        Assert::same((new ExcludeRule($pattern))->matches(self::subject($package, 'any')), $expected);
    }

    public function aPackageOnlyRuleMatchesEverySkill(): void
    {
        $rule = new ExcludeRule('acme/*');

        Assert::true($rule->matches(self::subject('acme/x', 'one')));
        Assert::true($rule->matches(self::subject('acme/x', 'two')));
    }

    public function aSkillGlobNarrowsTheRule(): void
    {
        $rule = new ExcludeRule('acme/*', 'debug-*');

        Assert::true($rule->matches(self::subject('acme/x', 'debug-tools')));
        Assert::false($rule->matches(self::subject('acme/x', 'deploy')));
        Assert::false($rule->matches(self::subject('other/x', 'debug-tools')));
    }

    public function toConfigIsAStringForAPackageOnlyRule(): void
    {
        Assert::same((new ExcludeRule('acme/*'))->toConfig(), 'acme/*');
        Assert::same((new ExcludeRule('acme/*', 'x'))->toConfig(), ['package' => 'acme/*', 'skill' => 'x']);
    }

    public function anAuditConfigExcludesWhenAnyRuleMatches(): void
    {
        $config = new AuditConfig([], exclude: [new ExcludeRule('acme/*', 'one'), new ExcludeRule('beta/*')]);

        Assert::true($config->excludes(self::subject('acme/x', 'one')));
        Assert::true($config->excludes(self::subject('beta/y', 'two')));
        Assert::false($config->excludes(self::subject('acme/x', 'two')));
        Assert::false((new AuditConfig([]))->excludes(self::subject('acme/x', 'one')));
    }

    /**
     * @param non-empty-string $package
     * @param non-empty-string $skill
     */
    private static function subject(string $package, string $skill): AuditSubject
    {
        return new AuditSubject($skill, $package, Path::create(\sys_get_temp_dir()), 'hash');
    }
}

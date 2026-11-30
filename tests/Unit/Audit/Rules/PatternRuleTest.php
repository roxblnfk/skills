<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Rules;

use LLM\Skills\Audit\Rules\PatternRule;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PatternRule::class)]
final class PatternRuleTest
{
    public function regexWithTheDelimiterCharacterCompiles(): void
    {
        $rule = PatternRule::fromRegex('home~/\.ssh', Severity::Warning);

        Assert::same($rule->match('cd home~/.ssh now'), 'home~/.ssh');
        Assert::null($rule->match('cd home/.ssh'));
    }

    public function regexDefaultsToCaseSensitiveWithGeneratedCodeAndMessage(): void
    {
        $rule = PatternRule::fromRegex('secret', Severity::Error);

        Assert::same($rule->code, 'custom-pattern');
        Assert::same($rule->severity, Severity::Error);
        Assert::same($rule->message, 'matches the project rule /secret/: "{match}"');
        Assert::same($rule->match('a secret'), 'secret');
        Assert::null($rule->match('a SECRET'));
    }

    public function regexWithAnEscapedDelimiterCharacterCompiles(): void
    {
        $rule = PatternRule::fromRegex('a\~b', Severity::Warning);

        Assert::same($rule->match('x a~b y'), 'a~b');
        Assert::null($rule->match('a\b'));
    }

    public function regexIgnoresCaseWhenAsked(): void
    {
        $rule = PatternRule::fromRegex('secret', Severity::Error, caseInsensitive: true);

        Assert::same($rule->match('a SeCrEt'), 'SeCrEt');
    }

    public function emptyCodeFallsBackToTheDefault(): void
    {
        Assert::same(PatternRule::fromRegex('x', Severity::Info, 'm', '')->code, 'custom-pattern');
        Assert::same(PatternRule::fromRegex('x', Severity::Info, 'm', 'my-code')->code, 'my-code');
    }

    public function invalidRegexIsRejected(): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('"(unclosed" is not a valid regular expression');

        PatternRule::fromRegex('(unclosed', Severity::Warning);
    }

    public function wordQuotesRegexMetacharacters(): void
    {
        $rule = PatternRule::fromWord('a.b(c)~', Severity::Warning);

        Assert::same($rule->code, 'custom-word');
        Assert::same($rule->match('see a.b(c)~ here'), 'a.b(c)~');
        Assert::null($rule->match('see axb(c)~ here'));
    }

    public function wordMatchesUnicodeCaseInsensitivelyOnWordBoundaries(): void
    {
        $rule = PatternRule::fromWord('злой', Severity::Warning);

        Assert::same($rule->match('Он ЗЛОЙ.'), 'ЗЛОЙ');
        Assert::null($rule->match('злойдух'));
    }
}

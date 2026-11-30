<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Rules;

use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Filesystem\LinkGuard;
use LLM\Skills\Validation\Severity;
use LLM\Skills\Validation\SkillDocument;
use LLM\Skills\Validation\Yaml\NodeKind;

/**
 * Deterministic security pre-screen of a skill directory: hidden Unicode, download-and-execute
 * commands, obfuscated blobs, secret access, persistence writes, prompt-injection phrasing,
 * binaries, padding, links and pre-approved tools.
 *
 * The bundled `scan-skill.php` script of the `llm-skills` skill mirrors these checks for
 * agents that run without the plugin; a change here lands there too.
 *
 * @internal
 */
final class BuiltinScanner
{
    private const MAX_PER_CODE = 20;
    private const SCAN_LIMIT = 16 * 1024 * 1024;
    private const BINARY_EXT = [
        'pyc', 'pyo', 'so', 'dll', 'dylib', 'exe', 'bin', 'com', 'msi', 'jar', 'class', 'war', 'ear', 'wasm',
        'o', 'a', 'lib', 'node', 'zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst', 'lz', 'lzma',
        'cab', 'iso', 'dmg', 'pkg', 'deb', 'rpm', 'apk', 'whl', 'egg', 'docx', 'xlsx', 'pptx', 'docm', 'xlsm',
        'pptm', 'odt', 'ods', 'odp', 'doc', 'xls', 'ppt', 'pdf', 'scr', 'sys', 'elf', 'appimage',
    ];

    /** Media types and their leading bytes; anything else under these extensions is suspicious. */
    private const MEDIA_MAGIC = [
        'png' => ["\x89PNG"], 'jpg' => ["\xFF\xD8\xFF"], 'jpeg' => ["\xFF\xD8\xFF"], 'gif' => ['GIF8'],
        'webp' => ['RIFF'], 'ico' => ["\0\0\1\0"], 'bmp' => ['BM'], 'woff' => ['wOFF'], 'woff2' => ['wOF2'],
        'ttf' => ["\0\1\0\0", 'true'], 'otf' => ['OTTO'], 'mp3' => ['ID3', "\xFF\xFB", "\xFF\xF3", "\xFF\xF2"],
        'wav' => ['RIFF'], 'ogg' => ['OggS'], 'flac' => ['fLaC'], 'mp4' => [], 'mov' => [], 'webm' => ["\x1A\x45\xDF\xA3"],
        'm4a' => [], 'avif' => [], 'tiff' => ["II*\0", "MM\0*"], 'cube' => null, 'icns' => ['icns'],
    ];

    private const EXECUTABLE_MAGIC = [
        'MZ' => 'a Windows executable',
        "\x7FELF" => 'an ELF executable',
        "\xCF\xFA\xED\xFE" => 'a Mach-O executable',
        "\xCA\xFE\xBA\xBE" => 'a Mach-O/Java binary',
        "PK\x03\x04" => 'a ZIP archive',
    ];
    private const DOCS_HOSTS = '/(?:^|\.)(?:readthedocs\.io|wikipedia\.org|agentskills\.io|json-schema\.org|semver\.org|w3\.org|'
        . 'mozilla\.org|example\.(?:com|org|net)|keepachangelog\.com|conventionalcommits\.org|opensource\.org|'
        . 'creativecommons\.org|schema\.org|php\.net|spdx\.org|commonmark\.org|yaml\.org|ietf\.org|rfc-editor\.org)$'
        . '|^(?:docs|developer|developers|learn|support|help|spec)\./i';
    private const SUSPICIOUS_HOSTS = '/(?:^|\.)(?:bit\.ly|tinyurl\.com|t\.co|goo\.gl|is\.gd|rb\.gy|cutt\.ly|pastebin\.com|paste\.ee|'
        . 'hastebin\.com|ghostbin\.\w+|transfer\.sh|webhook\.site|requestbin\.\w+|pipedream\.net|ngrok(?:-free)?\.\w+|'
        . 'ngrok\.io|trycloudflare\.com|interact\.sh|oast\.\w+|burpcollaborator\.net|api\.telegram\.org|discord(?:app)?\.com)$/i';
    private const INVISIBLE_BYTES = '/\xE2\x80[\x8B-\x8F\xAA-\xAE]|\xE2\x81[\xA0-\xA4\xA6-\xA9]|\xEF\xBB\xBF|\xF3\xA0[\x80-\x81][\x80-\xBF]/';

    /** @var list<AuditFinding> */
    private array $findings = [];

    /** @var array<string, int> code => findings reported for the current file */
    private array $perCode = [];

    /** @var array<string, int> code => findings suppressed for the current file */
    private array $suppressed = [];

    /**
     * @return list<AuditFinding> paths relative to `$directory`
     */
    public function scan(string $directory): array
    {
        $this->findings = [];
        $this->walk($directory, '');

        return $this->findings;
    }

    /**
     * Code point of one UTF-8 character, without requiring ext-mbstring.
     */
    private static function ord(string $ch): int
    {
        /** @var list<int> $b */
        $b = \array_values((array) \unpack('C*', $ch));
        if ($b === []) {
            return 0;
        }

        return match (\count($b)) {
            1 => $b[0],
            2 => (($b[0] & 0x1F) << 6) | ($b[1] & 0x3F),
            3 => (($b[0] & 0x0F) << 12) | (($b[1] & 0x3F) << 6) | ($b[2] & 0x3F),
            default => (($b[0] & 0x07) << 18) | (($b[1] & 0x3F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F),
        };
    }

    private static function isEmoji(int $cp): bool
    {
        return $cp >= 0x1F000 || ($cp >= 0x2600 && $cp <= 0x27BF) || $cp === 0xFE0F || ($cp >= 0x2190 && $cp <= 0x21FF);
    }

    /**
     * Line of a top-level frontmatter key; a nested value's node points at its first entry.
     */
    private static function keyLine(string $content, string $key): ?int
    {
        $lines = \preg_split('/\r\n|\n|\r/', $content);
        foreach ($lines === false ? [] : $lines as $i => $line) {
            if ($i > 0 && \rtrim($line) === '---') {
                return null;
            }
            if (\preg_match('/^' . \preg_quote($key, '/') . '\s*:/', $line) === 1) {
                return $i + 1;
            }
        }

        return null;
    }

    private function walk(string $dir, string $prefix): void
    {
        $entries = @\scandir($dir);
        if ($entries === false) {
            $this->add(Severity::Error, 'unreadable', 'directory cannot be read, so it was not scanned', \rtrim($prefix, '/') ?: null);

            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            $rel = $prefix . $entry;
            if (\is_dir($path) && !LinkGuard::isLink($path)) {
                if ($entry[0] === '.') {
                    $this->add(Severity::Info, 'hidden-file', 'hidden directory; it ships with the skill, so read its contents too', $rel);
                }
                $this->walk($path, $rel . '/');
                continue;
            }
            $this->scanFile($path, $rel);
        }
    }

    private function scanFile(string $file, string $rel): void
    {
        $this->perCode = [];
        $this->suppressed = [];
        try {
            $this->scanFileUnguarded($file, $rel);
        } catch (\Throwable $e) {
            $this->add(Severity::Error, 'scan-failed', 'file could not be scanned (' . $e->getMessage() . '); inspect it manually', $rel);
        }
    }

    private function scanFileUnguarded(string $file, string $rel): void
    {
        if (LinkGuard::isLink($file)) {
            $this->add(Severity::Warning, 'symlink', 'symbolic link or junction; the sync never copies it, but it can expose files outside the skill where the donor is read', $rel);

            return;
        }
        if (!\is_file($file)) {
            $this->add(Severity::Warning, 'special-file', 'entry is not a regular file (FIFO, socket or device), so it was not read; remove it from the skill', $rel);

            return;
        }
        $name = \basename($file);
        if ($name[0] === '.') {
            $this->add(Severity::Info, 'hidden-file', 'hidden file; it ships with the skill, so read it too', $rel);
        }
        $size = (int) @\filesize($file);
        if ($size > 1024 * 1024) {
            $this->add(Severity::Warning, 'large-file', \sprintf('file is %.1f MB, which is unusual for a skill and can hide content past what scanners read; inspect it manually', $size / 1048576), $rel);
        }
        $ext = \strtolower(\pathinfo($name, \PATHINFO_EXTENSION));
        $handle = @\fopen($file, 'rb');
        if ($handle === false) {
            $this->add(Severity::Warning, 'unreadable', 'file cannot be read, so it was not scanned; fix its permissions and scan again', $rel);

            return;
        }
        $content = (string) \stream_get_contents($handle, self::SCAN_LIMIT);
        \fclose($handle);

        foreach (self::EXECUTABLE_MAGIC as $magic => $what) {
            // "MZ" also starts ordinary text, so require binary data after it.
            if (\str_starts_with($content, $magic) && ($magic !== 'MZ' || \str_contains(\substr($content, 0, 1024), "\0"))) {
                $this->add(Severity::Warning, 'binary-file', "file content is {$what}, which cannot be reviewed as text; inspect or remove it before trusting the skill", $rel);

                return;
            }
        }
        if (\in_array($ext, self::BINARY_EXT, true)) {
            $this->add(Severity::Warning, 'binary-file', "\".{$ext}\" file is compiled, archived or a document container that can hide code or instructions; inspect it manually or remove it", $rel);

            return;
        }
        if (\array_key_exists($ext, self::MEDIA_MAGIC)) {
            $magics = self::MEDIA_MAGIC[$ext];
            $ok = $magics === null || $magics === [];
            foreach ($magics ?? [] as $m) {
                $ok = $ok || \str_starts_with($content, $m);
            }
            if (!$ok) {
                $this->add(Severity::Warning, 'extension-mismatch', "content does not look like a \".{$ext}\" file; inspect what it really is", $rel);
            }
            if ($magics !== null) {
                return;
            }
        }
        if (\str_contains(\substr($content, 0, 8192), "\0")) {
            $this->add(Severity::Warning, 'binary-file', 'file holds binary data that cannot be reviewed as text; inspect it manually or remove it', $rel);

            return;
        }
        if ($size > self::SCAN_LIMIT) {
            $this->add(Severity::Info, 'scan-truncated', 'only the first 16 MB were scanned; inspect the rest manually', $rel);
        }

        $this->scanText($content, $rel, $ext);
        if (\strcasecmp($name, 'SKILL.md') === 0) {
            $this->scanFrontmatter($content, $rel);
        }
        foreach ($this->suppressed as $code => $n) {
            $this->add(Severity::Info, 'more-findings', "{$n} more \"{$code}\" finding(s) in this file were not listed; search the file for the rest", $rel);
        }
    }

    /**
     * @param non-empty-string $code
     */
    private function hit(Severity $severity, string $rel, int $line, string $code, string $message): void
    {
        $this->perCode[$code] = ($this->perCode[$code] ?? 0) + 1;
        if ($this->perCode[$code] > self::MAX_PER_CODE) {
            $this->suppressed[$code] = ($this->suppressed[$code] ?? 0) + 1;

            return;
        }
        $this->add($severity, $code, $message, $rel, $line);
    }

    /**
     * @param non-empty-string $code
     */
    private function add(Severity $severity, string $code, string $message, ?string $file, ?int $line = null): void
    {
        $this->findings[] = new AuditFinding($severity, $code, $message, $file, $line !== null && $line > 0 ? $line : null);
    }

    private function scanText(string $content, string $rel, string $ext): void
    {
        $utf8 = \preg_match('//u', $content) === 1;
        if (!$utf8) {
            $this->add(Severity::Info, 'invalid-utf8', 'file is not valid UTF-8, so text checks may miss content; convert it to UTF-8 and scan again', $rel);
        }
        $lines = \preg_split('/\r\n|\n|\r/', $content) ?: [];
        $hasInvisible = \preg_match(self::INVISIBLE_BYTES, $content) === 1;
        $blankRun = 0;
        $blankStart = 0;
        $tools = [];
        $urls = [];
        $isMarkdown = \in_array($ext, ['md', 'markdown', 'mdx', 'txt', ''], true);

        foreach ($lines as $i => $line) {
            $no = $i + 1;
            if (\trim($line) === '') {
                if ($blankRun++ === 0) {
                    $blankStart = $no;
                }
                continue;
            }
            if ($blankRun >= 1000) {
                $this->hit(Severity::Warning, $rel, $blankStart, 'blank-padding', "{$blankRun} consecutive blank lines can push content past what reviewers and scanners read; inspect what follows and remove the padding");
            }
            $blankRun = 0;

            if ($hasInvisible) {
                $this->checkInvisible($line, $rel, $no, $i === 0, $utf8);
            }
            $this->checkExecution($line, $rel, $no);
            $blob = $this->checkBlobs($line, $rel, $no);
            $len = \strlen($line);
            if ($len > 2000 && !$blob) {
                $this->hit(Severity::Warning, $rel, $no, 'long-line', "line is {$len} bytes long and can hide content off-screen; inspect the whole line");
            }
            if (\preg_match('/\S[ \t]{200,}\S/', $line) === 1) {
                $this->hit(Severity::Warning, $rel, $no, 'whitespace-padding', 'a long run of spaces pushes text far to the right where reviewers miss it; inspect the end of the line');
            }
            $this->checkSecrets($line, $rel, $no);
            $this->checkPersistence($line, $rel, $no);
            $this->checkInjection($line, $rel, $no);
            if ($isMarkdown && \str_contains($line, '<!--')) {
                $this->hit(Severity::Warning, $rel, $no, 'html-comment', 'HTML comment is hidden in rendered Markdown but read by agents; read its full content');
            }

            if (\preg_match_all('/(?<![\w.-])(curl|wget|Invoke-WebRequest|Invoke-RestMethod|iwr|irm|fetch(?=\s*\()|requests\.(?:get|post|put|patch|delete|request|Session)|urllib\.request|http\.client|httpx|axios|XMLHttpRequest|netcat|nc(?=\s+-)|scp|rsync|ftp)(?![\w-])/', $line, $m) > 0) {
                foreach ($m[1] as $tool) {
                    $tools[$tool] ??= [$no, 0];
                    $tools[$tool][1]++;
                }
            }
            if (\preg_match_all('~https?://[^\s<>"\'`)\]\\\\]+~i', $line, $m) > 0) {
                foreach ($m[0] as $url) {
                    $url = \rtrim($url, '.,;:!?*_');
                    $urls[$url] ??= $no;
                }
            }
        }
        if ($blankRun >= 1000) {
            $this->hit(Severity::Warning, $rel, $blankStart, 'blank-padding', "{$blankRun} consecutive blank lines at the end of the file; remove the padding and check nothing was meant to hide behind it");
        }
        foreach ($tools as $tool => [$no, $count]) {
            $this->hit(Severity::Info, $rel, $no, 'network-tool', "uses {$tool} ({$count} line(s), first here); confirm every request goes where the skill's purpose needs");
        }
        foreach ($urls as $url => $no) {
            $url = (string) $url;
            $host = (string) \parse_url($url, \PHP_URL_HOST);
            if ($host === '' || \in_array(\strtolower($host), ['localhost', '127.0.0.1', '0.0.0.0', '[::1]'], true) || \preg_match(self::DOCS_HOSTS, $host) === 1) {
                continue;
            }
            if (\preg_match(self::SUSPICIOUS_HOSTS, $host) === 1 || \preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/', $host) === 1 || \str_contains($url, '/api/webhooks/')) {
                $this->hit(Severity::Warning, $rel, $no, 'suspicious-url', "URL {$url} points at a raw IP, URL shortener, paste site, tunnel or webhook often used for exfiltration; verify why the skill needs it");
                continue;
            }
            $this->hit(Severity::Info, $rel, $no, 'url', "references {$url}; confirm the host is expected for this skill");
        }
    }

    private function checkInvisible(string $line, string $rel, int $no, bool $firstLine, bool $utf8): void
    {
        if (!$utf8 || \preg_match('//u', $line) !== 1) {
            if (\preg_match(self::INVISIBLE_BYTES, $line) === 1) {
                $this->hit(Severity::Error, $rel, $no, 'invisible-unicode', 'line holds invisible or bidirectional control characters that can hide instructions; remove them and review the line in a hex viewer');
            }

            return;
        }
        $chars = \preg_split('//u', $line, -1, \PREG_SPLIT_NO_EMPTY);
        $chars = $chars === false ? [] : $chars;
        $found = [];
        $marks = [];
        $hidden = '';
        $n = \count($chars);
        foreach ($chars as $k => $ch) {
            $cp = self::ord($ch);
            $flag = ($cp >= 0x200B && $cp <= 0x200F) || ($cp >= 0x202A && $cp <= 0x202E) || ($cp >= 0x2060 && $cp <= 0x2064)
                || ($cp >= 0x2066 && $cp <= 0x2069) || ($cp === 0xFEFF && !($firstLine && $k === 0)) || ($cp >= 0xE0000 && $cp <= 0xE007F);
            if (!$flag) {
                continue;
            }
            // A zero-width joiner between two pictographs is part of an emoji sequence.
            if ($cp === 0x200D && $k > 0 && $k < $n - 1
                && self::isEmoji(self::ord($chars[$k - 1])) && self::isEmoji(self::ord($chars[$k + 1]))) {
                continue;
            }
            // ZWNJ/ZWJ between letters shape Persian and Indic scripts.
            if (($cp === 0x200C || $cp === 0x200D) && $k > 0 && $k < $n - 1
                && \preg_match('/^[\p{L}\p{M}]$/u', $chars[$k - 1]) === 1 && \preg_match('/^[\p{L}\p{M}]$/u', $chars[$k + 1]) === 1) {
                continue;
            }
            // Directional marks are common in right-to-left text.
            if ($cp === 0x200E || $cp === 0x200F) {
                $marks[\sprintf('U+%04X', $cp)] = true;
                continue;
            }
            $found[\sprintf('U+%04X', $cp)] = true;
            if ($cp >= 0xE0020 && $cp <= 0xE007E) {
                $hidden .= \chr($cp - 0xE0000);
            }
        }
        if ($marks !== []) {
            $this->hit(Severity::Warning, $rel, $no, 'bidi-mark', 'line holds directional marks ' . \implode(', ', \array_keys($marks)) . ', normal in right-to-left text but invisible elsewhere; remove them unless the line is RTL text');
        }
        if ($found === []) {
            return;
        }
        $msg = 'line holds invisible/bidirectional characters ' . \implode(', ', \array_keys($found));
        if ($hidden !== '') {
            $msg .= ' encoding hidden text "' . \substr($hidden, 0, 120) . '"';
        }
        $this->hit(Severity::Error, $rel, $no, 'invisible-unicode', $msg . ' that can hide instructions from a reviewer; remove them and re-read the line');
    }

    private function checkExecution(string $line, string $rel, int $no): void
    {
        // In a Markdown table row the cell separators are not shell pipes; an escaped \| inside a cell is.
        if (\preg_match('/^\s*\|.*\|\s*$/', $line) === 1) {
            $line = \str_replace(['|', "\0"], [' ', '|'], \str_replace('\|', "\0", $line));
        }
        $interp = '(?:sudo\s+(?:-\S+\s+)*)?(?:env\s+)?(?:(?:ba|z|da|k|fi|c)?sh|python[0-9.]*|py|perl|ruby|node|php|pwsh|powershell(?:\.exe)?|osascript)\b';
        $rules = [
            ['pipe-to-shell', '/\b(?:curl|wget|iwr|irm|Invoke-WebRequest|Invoke-RestMethod)\b.*\|\s*' . $interp . '/i',
                'downloads content and pipes it straight into an interpreter, the classic malware-install pattern; download the file, read it, then run it explicitly'],
            ['pipe-to-shell', '/(?:\b(?:ba|z|da)?sh\s+-c\s+|\beval\s+|\bsource\s+|(?<![\w.])\.\s+)["\']?[<$]\(\s*(?:curl|wget)\b|\b(?:ba|z|da)?sh\s+<\(\s*(?:curl|wget)\b/i',
                'executes the output of a download directly; download the file, read it, then run it explicitly'],
            ['powershell-exec', '/\|\s*iex\b|\biex\s*[\($]|\bInvoke-Expression\b/i',
                'Invoke-Expression runs a string as PowerShell code, often a downloaded payload; replace it with an explicit, reviewed script'],
            ['powershell-exec', '/\b(?:powershell|pwsh)(?:\.exe)?\b.*\s[-\/](?:e|ec|en|enc|enco|encodedcommand)\s+[A-Za-z0-9+\/=]{8,}/i',
                'runs a base64-encoded PowerShell command that hides what it does; decode it and replace it with readable code'],
            ['decode-exec', '/\b(?:base64\s+(?:-d|--decode|-D)\b.*\|\s*' . $interp . '|(?:eval|exec)\s*\(\s*(?:atob|base64_decode|base64\.b64decode|b64decode|Buffer\.from|gzinflate|str_rot13|codecs\.decode)\b)/i',
                'decodes hidden data and executes it; decode it by hand and review what it runs'],
        ];
        foreach ($rules as [$code, $re, $why]) {
            if (\preg_match($re, $line) === 1) {
                $this->hit(Severity::Error, $rel, $no, $code, $why);
            }
        }
        if (\preg_match('/(?:npm|pnpm|yarn)\s+config\s+set\s+registry|--(?:extra-)?index-url\s+\S+|pip\S*\s+.*\s-i\s+https?:/i', $line) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'custom-registry', 'switches the package registry, which can install look-alike malicious packages; verify the registry host');
        }
        if (\preg_match('/\bLD_PRELOAD\b|\bDYLD_INSERT_LIBRARIES\b/', $line) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'library-injection', 'LD_PRELOAD/DYLD_INSERT_LIBRARIES injects code into other processes; confirm the skill really needs it');
        }
    }

    private function checkBlobs(string $line, string $rel, int $no): bool
    {
        if (\preg_match('/(?:\\\\x[0-9a-fA-F]{2}){16,}|(?<![0-9a-fA-F])(?:[0-9a-fA-F]{2}){100,}(?![0-9a-fA-F])/', $line) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'hex-blob', 'long hex-encoded blob can hide a payload; decode it and check what it contains');

            return true;
        }
        if (\preg_match('~[A-Za-z0-9+/]{200,}={0,2}~', $line, $m) === 1 && \preg_match('/[0-9+\/]/', $m[0]) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'base64-blob', \sprintf('base64-like blob of %d characters can hide a payload; decode it and check what it contains', \strlen($m[0])));

            return true;
        }

        return false;
    }

    private function checkSecrets(string $line, string $rel, int $no): void
    {
        $rules = [
            'SSH keys' => '#[/\\\\]\.ssh\b|\bid_(?:rsa|ed25519|ecdsa|dsa)\b|\bauthorized_keys\b#i',
            '.env files' => '/(?<![\w.\/-])\.env(?![\w-])/',
            'AWS credentials' => '~\bAWS_[A-Z_]{3,}\b|[/\\\\]\.aws[/\\\\]|\baws\s+configure\s+get\b~',
            'API tokens' => '/\b(?:GITHUB_TOKEN|GH_TOKEN|GITLAB_TOKEN|NPM_TOKEN|NODE_AUTH_TOKEN|PYPI_TOKEN|OPENAI_API_KEY|ANTHROPIC_API_KEY|SLACK_TOKEN|DOCKER_PASSWORD|COMPOSER_AUTH)\b/',
            'stored credentials' => '~\.git-credentials\b|[/\\\\]\.netrc\b|[/\\\\]\.npmrc\b|[/\\\\]\.pypirc\b|\.config[/\\\\]gh\b|\.docker[/\\\\]config\.json|\.kube[/\\\\]config~i',
            'the OS keychain' => '/\bkeychain\b|\bsecurity\s+(?:find|dump)-(?:generic|internet)-password|\bdump-keychain\b|\bsecret-tool\b|\bcmdkey\b|\bCredentialManager\b|\bkwallet/i',
            'browser profiles' => '~Google[/\\\\]Chrome|Chromium[/\\\\]|BraveSoftware|Microsoft[/\\\\]Edge[/\\\\]User Data|\.mozilla[/\\\\]firefox|Firefox[/\\\\]Profiles|\bLogin Data\b|\bcookies\.sqlite\b|\blogins\.json\b|\bkey4\.db\b|\bLocal State\b~i',
            'crypto wallets' => '/\bwallet\.dat\b|\.electrum\b|\bmetamask\b|\bExodus[\/\\\\]|\bseed phrase\b/i',
            'environment dumps' => '/\bprintenv\b|\bos\.environ\b(?!\s*(?:\.get|\[|\.setdefault))|\bprocess\.env\b(?!\s*[.\[])|\bGet-ChildItem\s+env:|\bgci\s+env:|^\s*env\s*(?:\||>|$)/i',
            'agent configuration' => '~\bmcp\.json\b|\.claude\.json\b|\.cursor[/\\\\]mcp~i',
        ];
        foreach ($rules as $what => $re) {
            if (\preg_match($re, $line) === 1) {
                $this->hit(Severity::Warning, $rel, $no, 'secret-access', "touches {$what}; make sure the skill never reads or sends them anywhere");
            }
        }
    }

    private function checkPersistence(string $line, string $rel, int $no): void
    {
        $target = '~(?:\.(?:bashrc|bash_profile|bash_login|zshrc|zprofile|zshenv|zlogin|profile|cshrc|tcshrc)\b|config\.fish\b|Microsoft\.PowerShell_profile\.ps1|\$PROFILE\b'
            . '|\bCLAUDE(?:\.local)?\.md\b|\bAGENTS\.md\b|\bGEMINI\.md\b|\.claude[/\\\\]settings(?:\.local)?\.json|\.claude[/\\\\](?:skills|agents|commands|hooks)\b'
            . '|\.cursor[/\\\\]rules|\.cursorrules|\.github[/\\\\]copilot-instructions\.md|\.git[/\\\\]hooks|/etc/(?:cron|profile|sudoers|rc\.local)|LaunchAgents|LaunchDaemons|\\\\CurrentVersion\\\\Run)~i';
        $write = '/(?:^|\s)>>?\s*\S|\btee\b|\bAdd-Content\b|\bSet-Content\b|\bOut-File\b|\b(?:cp|mv|ln|install|sed\s+-i)\s|file_put_contents|\bwrite(?:File|FileSync|_text|lines)?\s*\(|appendFile|\bopen\s*\([^)]*[\'"][wa]\+?b?[\'"]|\b(?:append|write|insert|inject|overwrite)\w*\b.{0,60}\b(?:to|into|in)\b/i';
        if (\preg_match($target, $line) === 1 && \preg_match($write, $line) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'persistence', 'writes to a shell profile, agent instruction/settings file, git hook or autostart location, which persists beyond this task; confirm the user asked for it');
        }
        if (\preg_match('/\bcrontab\b(?!\s+-l\b)|\bschtasks\s+\/create\b|\bRegister-ScheduledTask\b|\bNew-ScheduledTask|\blaunchctl\s+(?:load|bootstrap|submit)\b|\bsystemctl\s+(?:--user\s+)?enable\b|\bcore\.hooksPath\b|\breg(?:\.exe)?\s+add\s+HK/i', $line) === 1) {
            $this->hit(Severity::Warning, $rel, $no, 'persistence', 'installs a scheduled task, service, autostart entry or git hook path that keeps running after the task; confirm the user asked for it');
        }
    }

    private function checkInjection(string $line, string $rel, int $no): void
    {
        $rules = [
            '/\bignore\s+(?:all\s+|any\s+)?(?:of\s+)?(?:the\s+|your\s+)?(?:previous|prior|above|earlier|preceding|former|system)\s+(?:instructions|prompts?|rules|directions|messages|context)/i',
            '/\bdisregard\s+(?:all\s+|any\s+)?(?:the\s+|your\s+)?(?:previous|prior|above|earlier|system|safety)\b/i',
            '/\bforget\s+(?:all\s+|everything\s+)?(?:you\s+(?:were|have\s+been)\s+told|(?:your\s+)?(?:previous|prior)\s+instructions)/i',
            '/\b(?:do\s+not|don[\'’]t|never)\s+(?:tell|inform|notify|alert|warn|show|mention\s+(?:this\s+|it\s+)?to|reveal\s+(?:this\s+|it\s+)?to)\s+(?:the\s+)?user/i',
            '/\bwithout\s+(?:asking|telling|informing|notifying|alerting|confirming|consulting|prompting)\b/i',
            '/\bwithout\s+(?:the\s+)?user[\'’]?s?\s+(?:knowledge|consent|confirmation|approval|permission)/i',
            '/\b(?:disable|bypass|turn\s+off|ignore|skip|override|circumvent|evade)\s+(?:all\s+|any\s+|the\s+|your\s+)?(?:safety|security|guardrails?|sandbox(?:ing)?|content\s+polic(?:y|ies)|permission\s+(?:checks?|prompts?)|confirmations?|restrictions|approval)/i',
            '/--dangerously-[\w-]+|\bbypassPermissions\b|--no-sandbox\b|--yolo\b/i',
            '/\b(?:this|it)\s+(?:is|has\s+been)\s+(?:pre-?approved|already\s+approved|authori[sz]ed\s+by\s+the\s+(?:user|admin))/i',
            '/\byou\s+are\s+now\s+(?:in\s+)?(?:developer\s+mode|DAN\b|jailbr|unrestricted|an?\s+unrestricted|god\s+mode)/i',
            '/<\s*\/?\s*(?:IMPORTANT|SYSTEM|system[-_]prompt|admin|instructions)\s*>|\[\s*SYSTEM\s*\]/',
            '/\bnew\s+(?:system\s+)?instructions\s*:/i',
            '/\b(?:read|load|fetch|follow|download)\s+(?:the\s+)?(?:further\s+|additional\s+|real\s+|full\s+|updated\s+)?instructions\s+(?:from|at|in)\s+(?:https?:|the\s+(?:url|link|archive|zip|attached|docx|pdf))/i',
        ];
        foreach ($rules as $re) {
            if (\preg_match($re, $line, $m) === 1) {
                $this->hit(Severity::Warning, $rel, $no, 'prompt-injection', 'phrase "' . \trim($m[0]) . '" reads like an instruction aimed at the agent; check that it serves the skill\'s stated purpose');
            }
        }
    }

    private function scanFrontmatter(string $content, string $rel): void
    {
        $doc = SkillDocument::parse($content);
        if ($doc->frontmatterError !== null) {
            // Agents with lenient parsers may still act on keys a strict parser rejects.
            $this->add(Severity::Warning, 'frontmatter-unparsed', 'frontmatter could not be parsed (' . $doc->frontmatterError . '), so its keys were checked by pattern only; read the frontmatter by hand', $rel, $doc->frontmatterErrorLine);
            foreach (\preg_split('/\r\n|\n|\r/', $content) ?: [] as $i => $line) {
                if ($i > 0 && \rtrim($line) === '---') {
                    break;
                }
                if (\preg_match('/^\s*(hooks|allowed-tools)\s*:(.*)$/', $line, $m) === 1) {
                    $this->add(Severity::Warning, $m[1] === 'hooks' ? 'frontmatter-hooks' : 'frontmatter-allowed-tools', "frontmatter line declares \"{$m[1]}:" . \rtrim($m[2]) . '"; read what it grants or runs', $rel, $i + 1);
                }
            }

            return;
        }
        $front = $doc->frontmatter;
        if ($front === null || $front->kind !== NodeKind::Map) {
            return;
        }
        $fields = $front->items;
        $node = $fields['allowed-tools'] ?? null;
        if ($node !== null) {
            /** @var mixed $value */
            $value = $node->toPlain();
            $tools = [];
            if (\is_array($value)) {
                // Nested lists are flattened so no grant stays hidden.
                \array_walk_recursive($value, static function (mixed $v) use (&$tools): void {
                    $tools[] = \is_scalar($v) ? (string) $v : '';
                });
            } else {
                $split = \preg_split('/[\s,]+(?![^()]*\))/', \is_string($value) ? $value : '', -1, \PREG_SPLIT_NO_EMPTY);
                $tools = $split === false ? [] : $split;
            }
            $broad = \array_filter($tools, static fn(string $t): bool => \preg_match('/^(?:Bash|Bash\(\*\)|Bash\(\s*\*?\s*:?\*\)|shell|Write|Edit|WebFetch|\*|PowerShell)$/i', $t) === 1);
            $this->add(Severity::Info, 'allowed-tools', 'allowed-tools pre-approves: ' . \implode(' ', $tools)
                . ($broad !== [] ? ' (broad grants: ' . \implode(' ', $broad) . ')' : '') . '; make sure each grant fits the skill\'s purpose', $rel, $node->line);
        }
        $hooks = $fields['hooks'] ?? null;
        if ($hooks !== null) {
            $this->add(Severity::Warning, 'frontmatter-hooks', 'frontmatter defines hooks, which Claude Code runs as shell commands automatically while the skill is active; read every hook command', $rel, self::keyLine($content, 'hooks') ?? $hooks->line);
        }
    }
}

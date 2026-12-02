<?php
declare(strict_types=1);

namespace Itools\ZenDB\Tests\Source;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_pop, count, dirname, end, file_get_contents, implode, in_array, is_array, is_file, ltrim, sort, str_ends_with, str_replace, strrchr, strtolower, substr, token_get_all;
use const SORT_NATURAL, T_ATTRIBUTE, T_COALESCE_EQUAL, T_COMMENT, T_CONCAT_EQUAL, T_CURLY_OPEN, T_DOC_COMMENT, T_DOLLAR_OPEN_CURLY_BRACES, T_DOUBLE_COLON, T_FUNCTION, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STRING, T_THROW, T_VARIABLE, T_WHITESPACE;

/**
 * Fails when a throw statement, trigger_error() call or log call in the shipped
 * source HTML-encodes any part of its message: in the statement itself, or through
 * a variable that got encoded text earlier in the same function body.
 *
 * A message is plain text, and whatever prints it encodes it for where it goes:
 * a page, a log, the command line or JSON. To fix a failure, take the encode out
 * of the message; the code that prints the message encodes it there.
 *
 * The scan reads one function body at a time, so it can't see a value that was
 * encoded in another function and passed in. It reads each body top to bottom,
 * so a variable encoded in one branch of an if and used in a message in the
 * other branch is reported.
 *
 * The original of this file lives in the internal docs repo under programming/;
 * each repo carries a copy in its source-tests folder (tests/Source, or
 * tests/Integration where that split exists). The copies change only the
 * namespace line (CMS Builder also adjusts SCAN_PATHS and MESSAGE_CALLS). Edit
 * the original and re-copy rather than editing a copy.
 */
class PlainMessagesTest extends TestCase
{
    /** Folders and files to scan, relative to the repo root */
    private const SCAN_PATHS = ['src'];

    /** Calls whose arguments are a message, in lowercase. The log calls hand their message to trigger_error() */
    private const MESSAGE_CALLS = ['trigger_error', 'logdeprecation', 'logwarning'];

    /** Function and method names that HTML-encode, in lowercase */
    private const ENCODERS = ['h', 'htmlspecialchars', 'htmlentities', 'htmlencode', 'htmlencodef'];

    public function testMessagesAreNotHtmlEncoded(): void
    {
        $root     = dirname(__DIR__, 2);
        $problems = [];

        foreach (self::SCAN_PATHS as $path) {
            $files = is_file("$root/$path") ? ["$root/$path"] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$path", RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $file = (string)$file; // the iterator gives SplFileInfo objects, which convert to the path
                if (!str_ends_with($file, '.php')) {
                    continue;
                }
                $relative = ltrim(str_replace($root, '', $file), '/\\');
                foreach (self::findEncodedMessages((string)file_get_contents($file)) as $finding) {
                    $problems[] = "$relative:$finding";
                }
            }
        }
        sort($problems, SORT_NATURAL);

        $this->assertSame([], $problems, "These messages are HTML-encoded. Take the encode out; the code that prints a message encodes it:\n  " . implode("\n  ", $problems));
    }

    /**
     * The scan finds every way an encode can reach a message, and leaves encodes
     * that only reach output alone.
     */
    public function testTheScanFindsEachWayToEncode(): void
    {
        $source = <<<'__PHP__'
            <?php
            function inTheStatement($key, $value, $found, $mode)
            {
                throw new RuntimeException("Unknown key `{$h($key)}`");
                throw new RuntimeException('Unknown key ' . self::h($key));
                throw new RuntimeException('Unknown key ' . SharedHelpers::h($key));
                throw new RuntimeException('Unknown key ' . \htmlspecialchars($key));
                @trigger_error('Unknown key ' . htmlentities($key), E_USER_WARNING);
                self::logDeprecation('Replace ' . $value->htmlEncode());
                $row = $found ?? throw new InvalidArgumentException(
                    'Unknown key ' . DB::h($key)
                );
                $mode = match ($mode) {
                    'a', 'b' => throw new RuntimeException('Unknown mode ' . h($mode)),
                    default  => h($mode),
                };
                echo h($key);
                throw new RuntimeException("Unknown key `$key`, see $h(docs)");
                throw new RuntimeException("Unknown row $row");
            }

            function throughVariables($key, $label, $raw)
            {
                $key     = self::h($key);
                $keyStr  = "'$key'";
                $message = "Replace [$keyStr]";
                $message .= '.';
                echo $key;
                @trigger_error($message, E_USER_DEPRECATED);
                $encode = self::h(...);
                throw new RuntimeException('Unknown label ' . $encode($label));
                $label = htmlspecialchars($label);
                echo $label;
                $label = $raw;
                throw new RuntimeException("Unknown label $label");
            }

            function anotherFunction($key)
            {
                throw new RuntimeException("Unknown key $key");
            }

            function logWarning(string $message): void {}
            __PHP__;

        $this->assertSame([
            '4 calls $h()',
            '5 calls h()',
            '6 calls h()',
            '7 calls \htmlspecialchars()',
            '8 calls htmlentities()',
            '9 calls htmlEncode()',
            '11 calls h()',
            '14 calls h()',
            '29 uses $message, encoded on line 24',
            '31 uses $encode, encoded on line 30',
        ], self::findEncodedMessages($source));
    }

    /**
     * Each encode that reaches a message, as "line what" text.
     *
     *     self::findEncodedMessages('<?php throw new Error(h($name));'); // ['1 calls h()']
     *
     * @return list<string>
     */
    private static function findEncodedMessages(string $source): array
    {
        $tokens      = token_get_all($source);
        $findings    = [];
        $encoded     = [];    // variable name => line of the encode it holds, in the function body being read
        $outerBodies = [];    // per open function body: the bracket depth it opened at, and the outer body's $encoded
        $assignments = [];    // token index where an assignment ends => what it changes in $encoded
        $depth       = 0;
        $inSignature = false; // between `function` and the { of its body

        foreach ($tokens as $i => $token) {
            // An assignment takes effect where its statement ends, so a message inside it sees the old value
            foreach ($assignments[$i] ?? [] as [$variable, $encodedOn, $replacesValue]) {
                if ($encodedOn !== null) {
                    $encoded[$variable] = $encodedOn;
                }
                elseif ($replacesValue) { // a plain = with no encode clears the variable; .= and ??= keep it
                    unset($encoded[$variable]);
                }
            }

            // Each function body starts with no encoded variables
            if ($inSignature && $token === '{') {
                $outerBodies[] = [$depth, $encoded];
                $encoded       = [];
                $inSignature   = false;
            }
            $depth += self::bracket($token);
            if ($token === '}' && $outerBodies !== [] && end($outerBodies)[0] === $depth) {
                [, $encoded] = array_pop($outerBodies);
            }

            if (is_array($token) && $token[0] === T_FUNCTION) {
                $inSignature = true;
            }
            elseif ($token === ';') {
                $inSignature = false; // a `use function` line, or a method with no body
            }
            elseif (self::startsMessage($tokens, $i)) {
                foreach (self::encodesIn($tokens, $i, $encoded) as [, $finding]) {
                    $findings[] = $finding;
                }
            }
            elseif (!$inSignature && self::isAssignment($tokens, $i)) {
                $encodedOn = self::encodesIn($tokens, $i, $encoded)[0][0] ?? null;
                $assignments[self::statementEnd($tokens, $i)][] = [$token[1], $encodedOn, self::nextToken($tokens, $i) === '='];
            }
        }

        return $findings;
    }

    /**
     * The encodes in the statement that starts at $start, as [line of the encode, "line what"]:
     * each call to one of ENCODERS, and each use of a variable in $encoded. A message nested
     * inside it is skipped: its text is thrown or logged, not part of this statement's value,
     * and it's reported on its own.
     *
     * @param array<string, int> $encoded Variable name => line of the encode it holds
     * @return list<array{int, string}>
     */
    private static function encodesIn(array $tokens, int $start, array $encoded): array
    {
        $found = [];
        for ($i = $start + 1, $end = self::statementEnd($tokens, $start); $i < $end; $i++) {
            $token = $tokens[$i];
            if (self::startsMessage($tokens, $i)) {
                $i = self::statementEnd($tokens, $i);
            }
            elseif (self::isEncoderCall($tokens, $i)) {
                $found[] = [$token[2], "$token[2] calls $token[1]()"];
            }
            elseif (is_array($token) && $token[0] === T_VARIABLE && isset($encoded[$token[1]])) {
                $found[] = [$encoded[$token[1]], "$token[2] uses $token[1], encoded on line {$encoded[$token[1]]}"];
            }
        }
        return $found;
    }

    /**
     * Index of the token that ends the statement starting at $start: a ; or , outside
     * brackets, or the bracket that closes around it (a throw can be one arm of a match
     * or one argument of a call).
     */
    private static function statementEnd(array $tokens, int $start): int
    {
        $depth = 0;
        for ($i = $start + 1, $count = count($tokens); $i < $count; $i++) {
            $depth += self::bracket($tokens[$i]);
            if ($depth < 0 || ($depth === 0 && ($tokens[$i] === ';' || $tokens[$i] === ','))) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * True for a throw, or for a call (not a declaration) to one of MESSAGE_CALLS.
     */
    private static function startsMessage(array $tokens, int $i): bool
    {
        $token = $tokens[$i];
        if (!is_array($token)) {
            return false;
        }
        if ($token[0] === T_THROW) {
            return true;
        }

        $previous = self::previousToken($tokens, $i);
        return in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && in_array(self::lastNamePart($token[1]), self::MESSAGE_CALLS, true)
            && self::nextToken($tokens, $i) === '('
            && !(is_array($previous) && $previous[0] === T_FUNCTION);
    }

    /**
     * True when the token at $i calls one of ENCODERS: h(), self::h(), DB::h(), $h(),
     * \htmlspecialchars() or $value->htmlEncode().
     */
    private static function isEncoderCall(array $tokens, int $i): bool
    {
        $token = $tokens[$i];
        if (!is_array($token) || self::nextToken($tokens, $i) !== '(') {
            return false;
        }

        return match ($token[0]) {
            T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED => in_array(self::lastNamePart($token[1]), self::ENCODERS, true),
            T_VARIABLE                                         => in_array(strtolower(substr($token[1], 1)), self::ENCODERS, true),
            default                                            => false,
        };
    }

    /**
     * True for a variable set with =, .= or ??=, not a static property.
     */
    private static function isAssignment(array $tokens, int $i): bool
    {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE) {
            return false;
        }

        $next     = self::nextToken($tokens, $i);
        $previous = self::previousToken($tokens, $i);
        $operator = $next === '=' || (is_array($next) && in_array($next[0], [T_CONCAT_EQUAL, T_COALESCE_EQUAL], true));
        return $operator && !(is_array($previous) && $previous[0] === T_DOUBLE_COLON);
    }

    /**
     * 1 for a token that opens a bracket, -1 for one that closes one, 0 for anything else.
     * Text inside a string comes as whole tokens, so a ( in a string is never a bracket.
     */
    private static function bracket(array|string $token): int
    {
        if (is_array($token)) {
            return in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true) ? 1 : 0; // {$var}, ${var} and #[...]
        }
        return match ($token) {
            '(', '[', '{' => 1,
            ')', ']', '}' => -1,
            default       => 0,
        };
    }

    /**
     * The name after the last backslash, in lowercase: '\Foo\htmlEncode' → 'htmlencode'.
     */
    private static function lastNamePart(string $name): string
    {
        $afterBackslash = strrchr($name, '\\');
        return strtolower($afterBackslash === false ? $name : substr($afterBackslash, 1));
    }

    /**
     * The next token that isn't whitespace or a comment, or null at the end.
     */
    private static function nextToken(array $tokens, int $i): array|string|null
    {
        for ($i++, $count = count($tokens); $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $tokens[$i];
            }
        }
        return null;
    }

    /**
     * The previous token that isn't whitespace or a comment, or null at the start.
     */
    private static function previousToken(array $tokens, int $i): array|string|null
    {
        for ($i--; $i >= 0; $i--) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $tokens[$i];
            }
        }
        return null;
    }
}

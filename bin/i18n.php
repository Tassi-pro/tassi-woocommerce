<?php

declare(strict_types=1);

/*
 * Translation tools without WP-CLI or gettext:
 *
 *   php bin/i18n.php pot   Extracts the translatable strings into languages/tassi-woocommerce.pot
 *   php bin/i18n.php mo    Compiles every languages/*.po into its .mo
 *   php bin/i18n.php check Fails when a .po misses a string of the code, or has an empty translation
 */

const DOMAIN = 'tassi-woocommerce';
const FUNCTIONS = ['__' => 1, '_e' => 1, 'esc_html__' => 1, 'esc_html_e' => 1, 'esc_attr__' => 1, 'esc_attr_e' => 1, '_n' => 2];

$root = dirname(__DIR__);
$command = $argv[1] ?? '';

match ($command) {
    'pot' => file_put_contents("$root/languages/" . DOMAIN . '.pot', pot(extract_strings($root))) && print("languages/" . DOMAIN . ".pot written\n"),
    'mo' => compile_all($root),
    'check' => exit(check($root)),
    default => fwrite(STDERR, "Usage: php bin/i18n.php pot|mo|check\n") && exit(1),
};

/**
 * @return array<string, array{plural:?string, comments:list<string>, refs:list<string>}>
 */
function extract_strings(string $root): array
{
    $files = [$root . '/tassi-woocommerce.php'];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    $strings = [];
    // Plugin header, translated by WordPress in the plugin list.
    $header = (string) file_get_contents($root . '/tassi-woocommerce.php');
    foreach (['Plugin Name', 'Description'] as $field) {
        if (preg_match('/^\s*\*\s*' . $field . ':\s*(.+)$/m', $header, $m)) {
            add_string($strings, trim($m[1]), null, [], 'tassi-woocommerce.php');
        }
    }

    foreach ($files as $path) {
        $relative = substr($path, strlen($root) + 1);
        $tokens = token_get_all((string) file_get_contents($path));
        $comment = null;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) && stripos($token[1], 'translators:') !== false) {
                $comment = ['text' => trim(preg_replace('#^/\*+|\*+/$|^//#', '', $token[1]) ?? ''), 'line' => $token[2]];
                continue;
            }
            if (!is_array($token) || $token[0] !== T_STRING || !isset(FUNCTIONS[$token[1]])) {
                continue;
            }
            $args = call_arguments($tokens, $i + 1);
            $wanted = FUNCTIONS[$token[1]];
            $domain = $args[$wanted === 2 ? 3 : 1] ?? null;
            if ($domain !== DOMAIN || !isset($args[0]) || ($wanted === 2 && !isset($args[1]))) {
                continue;
            }
            $comments = $comment !== null && $token[2] - $comment['line'] <= 3 ? [$comment['text']] : [];
            add_string($strings, $args[0], $wanted === 2 ? $args[1] : null, $comments, $relative . ':' . $token[2]);
            $comment = null;
        }
    }

    return $strings;
}

/**
 * String literals passed as arguments of the call starting at $start (null for other expressions).
 *
 * @param array<int, mixed> $tokens
 * @return array<int, ?string>
 */
function call_arguments(array $tokens, int $start): array
{
    $i = $start;
    while (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_WHITESPACE) {
        $i++;
    }
    if (($tokens[$i] ?? null) !== '(') {
        return [];
    }
    $args = [];
    $current = [];
    $depth = 0;
    for ($i++; isset($tokens[$i]); $i++) {
        $token = $tokens[$i];
        if (in_array($token, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($token, [')', ']', '}'], true)) {
            if ($depth === 0) {
                break;
            }
            $depth--;
        } elseif ($token === ',' && $depth === 0) {
            $args[] = literal($current);
            $current = [];
            continue;
        }
        if (!(is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT], true))) {
            $current[] = $token;
        }
    }
    $args[] = literal($current);

    return $args;
}

/** @param list<mixed> $tokens */
function literal(array $tokens): ?string
{
    if (count($tokens) !== 1 || !is_array($tokens[0]) || $tokens[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $raw = $tokens[0][1];
    $body = substr($raw, 1, -1);

    return $raw[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body) : stripcslashes($body);
}

/**
 * @param array<string, array{plural:?string, comments:list<string>, refs:list<string>}> $strings
 * @param list<string> $comments
 */
function add_string(array &$strings, string $msgid, ?string $plural, array $comments, string $ref): void
{
    $strings[$msgid] ??= ['plural' => $plural, 'comments' => [], 'refs' => []];
    $strings[$msgid]['comments'] = array_values(array_unique([...$strings[$msgid]['comments'], ...$comments]));
    $strings[$msgid]['refs'][] = $ref;
}

function po_quote(string $text): string
{
    return '"' . addcslashes($text, "\\\"\n\t") . '"';
}

/** @param array<string, array{plural:?string, comments:list<string>, refs:list<string>}> $strings */
function pot(array $strings): string
{
    $out = "# Copyright (C) Tassi\n# This file is distributed under the MIT license.\nmsgid \"\"\nmsgstr \"\"\n"
        . "\"Project-Id-Version: Tassi for WooCommerce\\n\"\n"
        . "\"Report-Msgid-Bugs-To: https://github.com/Tassi-pro/tassi-woocommerce/issues\\n\"\n"
        . "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n"
        . "\"X-Domain: " . DOMAIN . "\\n\"\n";
    foreach ($strings as $msgid => $entry) {
        $out .= "\n";
        foreach ($entry['comments'] as $comment) {
            $out .= '#. ' . $comment . "\n";
        }
        $out .= '#: ' . implode(' ', $entry['refs']) . "\n";
        if (str_contains($msgid, '%')) {
            $out .= "#, php-format\n";
        }
        $out .= 'msgid ' . po_quote($msgid) . "\n";
        if ($entry['plural'] !== null) {
            $out .= 'msgid_plural ' . po_quote($entry['plural']) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n";
        } else {
            $out .= "msgstr \"\"\n";
        }
    }

    return $out;
}

/**
 * @return array<string, list<string>> msgid (with "\0" + plural when plural) => translations
 */
function parse_po(string $path): array
{
    $entries = [];
    $entry = [];
    $field = null;
    $flush = static function () use (&$entries, &$entry): void {
        if (isset($entry['msgid'])) {
            $key = $entry['msgid'] . (isset($entry['msgid_plural']) ? "\0" . $entry['msgid_plural'] : '');
            ksort($entry['msgstr']);
            $entries[$key] = array_values($entry['msgstr']);
        }
        $entry = [];
    };
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || $line[0] === '#') {
            if ($line === '') {
                $flush();
            }
            continue;
        }
        if (preg_match('/^(msgid|msgid_plural|msgstr)(?:\[(\d+)\])?\s+"(.*)"$/', $line, $m)) {
            $field = [$m[1], $m[2] === '' ? 0 : (int) $m[2]];
            $value = stripcslashes($m[3]);
            if ($m[1] === 'msgstr') {
                $entry['msgstr'][$field[1]] = $value;
            } else {
                $entry[$m[1]] = $value;
            }
        } elseif (preg_match('/^"(.*)"$/', $line, $m) && $field !== null) {
            if ($field[0] === 'msgstr') {
                $entry['msgstr'][$field[1]] .= stripcslashes($m[1]);
            } else {
                $entry[$field[0]] .= stripcslashes($m[1]);
            }
        }
    }
    $flush();

    return $entries;
}

/** @param array<string, list<string>> $entries */
function mo(array $entries): string
{
    ksort($entries, SORT_STRING);
    $ids = '';
    $strs = '';
    $idIndex = [];
    $strIndex = [];
    foreach ($entries as $id => $translations) {
        $str = implode("\0", $translations);
        $idIndex[] = [strlen($id), strlen($ids)];
        $ids .= $id . "\0";
        $strIndex[] = [strlen($str), strlen($strs)];
        $strs .= $str . "\0";
    }
    $n = count($entries);
    $idsStart = 28 + 16 * $n;
    $strsStart = $idsStart + strlen($ids);
    // Empty hash table, placed right after the two index tables (WordPress relies on its address).
    $out = pack('V7', 0x950412de, 0, $n, 28, 28 + 8 * $n, 0, $idsStart);
    foreach ($idIndex as [$length, $offset]) {
        $out .= pack('V2', $length, $idsStart + $offset);
    }
    foreach ($strIndex as [$length, $offset]) {
        $out .= pack('V2', $length, $strsStart + $offset);
    }

    return $out . $ids . $strs;
}

function compile_all(string $root): void
{
    foreach (glob("$root/languages/*.po") ?: [] as $po) {
        $entries = array_filter(parse_po($po), static fn (array $t): bool => implode('', $t) !== '');
        file_put_contents(substr($po, 0, -3) . '.mo', mo($entries));
        echo basename($po, '.po') . '.mo: ' . (count($entries) - 1) . " strings\n";
    }
}

function check(string $root): int
{
    $strings = extract_strings($root);
    $status = 0;
    foreach (glob("$root/languages/*.po") ?: [] as $po) {
        $entries = parse_po($po);
        foreach ($strings as $msgid => $entry) {
            $key = $msgid . ($entry['plural'] !== null ? "\0" . $entry['plural'] : '');
            if (implode('', $entries[$key] ?? []) === '') {
                fwrite(STDERR, basename($po) . ': missing translation for ' . po_quote($msgid) . "\n");
                $status = 1;
            }
        }
    }

    return $status;
}

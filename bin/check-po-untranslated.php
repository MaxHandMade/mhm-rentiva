<?php
/**
 * Untranslated-entry gate for the translation catalogs.
 *
 * bin/check-i18n-placeholders.php skips untranslated entries and says why: "an
 * empty msgstr is a different finding with its own gate". Until this file that
 * gate did not exist, in either plugin -- the sentence promised a check nobody
 * had written. build-i18n.py --verify-only compares committed catalogs to the
 * committed .po and passes an empty msgstr; msgfmt --statistics is not installed
 * in this environment (neither in the wpcli container nor on the host).
 *
 * A finding is an entry WordPress will show in its source language, or show as
 * a guess:
 *   empty                -- msgstr is empty (every line of it, not just the first)
 *   missing_msgstr       -- the entry has no msgstr at all
 *   missing_plural_form  -- a plural entry lacks msgstr[N] for an N the catalog's
 *                           own Plural-Forms header requires
 *   fuzzy                -- translated but flagged fuzzy. msgfmt would drop it;
 *                           `wp i18n make-mo` / `make-php` do NOT: gettext's Po
 *                           extractor stores fuzzy as a flag only, and the
 *                           generators skip only disabled (#~) or empty entries
 *                           (measured in the installed WP-CLI, 2026-09-13). So a
 *                           guess ships as if it were reviewed.
 *
 * The catalog is read the way WP-CLI reads it, because WP-CLI compiles what
 * WordPress loads (gettext's Extractors/Po.php in the installed phar): every
 * line is trim()med, so a directive may be indented, and a line that is empty
 * after trimming -- or is a bare "#" -- ends the entry. Values are gathered
 * across continuation lines before anything is judged. Each of these was learned
 * from a wrong "clean":
 *   - a multi-line msgid opens with `msgid ""`, the header's own first line, and
 *     a line-by-line check skipped it as the header;
 *   - Pro's tr_TR catalog has 119 valid translations whose first line is
 *     `msgstr ""`;
 *   - PCRE's \R without /u also matches the byte 0x85, the last byte of U+2705,
 *     and cut three real entries in two;
 *   - splitting only on EMPTY lines merged an entry after a tab-only separator
 *     into the header, and column-0 anchors ignored indented entries entirely
 *     (both from the review of Lite #48).
 *
 * The scan above only sees entries the catalog HAS, so a string the catalog
 * lacks altogether would pass. When the domain's template sits next to the
 * catalog (languages/<domain>.pot, the domain being the catalog's file name
 * without its -<locale>.po tail), the two are compared by (msgctxt, msgid):
 *   missing_from_catalog -- the template has the string, the catalog does not:
 *                           WordPress shows it in its source language and the
 *                           empty/fuzzy checks above never get to see it
 *   not_in_template      -- a live (non-#~) catalog entry the template no longer
 *                           has: the plugin dropped the string and the catalog
 *                           still carries it
 * A catalog with no template next to it is named in the output ("SABLON YOK"),
 * and what that does to the exit code depends on how the catalog got into the
 * scan set:
 *   - found by the default / --plugin-dir glob: exit 2. The full scan of a
 *     plugin that ships a template must not fall back to the blind state this
 *     comparison exists to end just because the .pot was deleted, renamed or
 *     does not match the catalog's name; a green step with a warning line nobody
 *     reads is that blind state. Findings (exit 1) still take precedence.
 *   - named on the command line: exit unchanged. That is how a one-off catalog
 *     or a fixture without a template is checked on purpose.
 *
 * Not findings: the header entry, and obsolete (#~) entries, which WP-CLI does
 * not compile.
 *
 * mhmrentiva_po_entries() is also the reader check-i18n-placeholders.php uses:
 * one reader for both gates, so a parsing defect is fixed once.
 *
 * Usage:
 *   php bin/check-po-untranslated.php [<catalog.po>...]
 *   php bin/check-po-untranslated.php --plugin-dir <plugin root>
 *   Default scan set: every languages/*.po in this plugin.
 *
 * Exit codes: 0 = clean · 1 = untranslated, missing or surplus entries found ·
 * 2 = nothing to read or compare (a named catalog is missing, a template that
 * exists cannot be read, the scan set is empty, or a globbed catalog has no
 * template). Never a silent pass.
 *
 * @package MHM_Rentiva
 */

declare(strict_types=1);

/**
 * Every entry of a PO catalog, header included, as WP-CLI would read it.
 *
 * Obsolete (#~) entries are not returned: all of their lines are comments, so
 * they never gain a msgid. The header is the entry whose joined msgid and
 * context are both empty; callers decide what to do with it.
 *
 * @return array<int, array{context: string, msgid: string, plural: bool, msgid_plural: string, msgstr: string, has_msgstr: bool, forms: array<int, string>, fuzzy: bool}>
 */
function mhmrentiva_po_entries(string $contents): array
{
    $blank = static function (): array {
        return [
            'context'      => '',
            'msgid'        => '',
            'has_msgid'    => false,
            'plural'       => false,
            'msgid_plural' => '',
            'msgstr'       => '',
            'has_msgstr'   => false,
            'forms'        => [],
            'fuzzy'        => false,
        ];
    };

    $entries = [];
    $entry   = $blank();
    $target  = null;

    // Line endings are spelled out, not \R: without /u, \R also matches the
    // byte 0x85 (NEL), the last byte of U+2705 (E2 9C 85). /u is not the fix
    // either: invalid UTF-8 makes preg_split() return false, and `?: []` would
    // turn that into a clean scan of nothing.
    $lines   = preg_split('/\r\n|\n|\r/', $contents) ?: [];
    $lines[] = ''; // Ends the last entry exactly as a separator would.

    foreach ($lines as $raw) {
        // trim(), as WP-CLI does. Its default character set does not include
        // 0x85, so this cannot re-open the \R defect.
        $line = trim($raw);

        if ($line === '' || $line === '#') {
            if ($entry['has_msgid']) {
                unset($entry['has_msgid']);
                $entries[] = $entry;
            }
            $entry  = $blank();
            $target = null;
            continue;
        }

        if (strpos($line, '#,') === 0) {
            if (preg_match('/(^|[\s,])fuzzy(,|\s|$)/', substr($line, 2)) === 1) {
                $entry['fuzzy'] = true;
            }
            continue;
        }

        // Every other comment, including obsolete `#~` lines.
        if ($line[0] === '#') {
            continue;
        }

        if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr(?:\[(\d+)\])?)\s+"(.*)"$/', $line, $m) === 1) {
            $keyword = $m[1];
            $value   = $m[3];

            if ($keyword === 'msgctxt') {
                $target            = 'context';
                $entry['context'] .= $value;
            } elseif ($keyword === 'msgid_plural') {
                // This gate judges the msgstr[N] lines, not the plural source;
                // check-i18n-markup.php compares msgstr[N>0] against it.
                $entry['plural']        = true;
                $target                 = 'msgid_plural';
                $entry['msgid_plural'] .= $value;
            } elseif ($keyword === 'msgid') {
                $entry['has_msgid'] = true;
                $target             = 'msgid';
                $entry['msgid']    .= $value;
            } elseif (isset($m[2]) && $m[2] !== '') {
                $entry['has_msgstr']       = true;
                $target                    = (int) $m[2];
                $entry['forms'][ $target ] = ( $entry['forms'][ $target ] ?? '' ) . $value;
            } else {
                $entry['has_msgstr'] = true;
                $target              = 'msgstr';
                $entry['msgstr']    .= $value;
            }
            continue;
        }

        if ($target !== null && preg_match('/^"(.*)"$/', $line, $m) === 1) {
            if (is_int($target)) {
                $entry['forms'][ $target ] .= $m[1];
            } else {
                $entry[ $target ] .= $m[1];
            }
        }
    }

    return $entries;
}

/**
 * Scan one catalog for entries that are not translated.
 *
 * @param string $path    Catalog to read.
 * @param int    $scanned Out: live entries examined (header and obsolete excluded).
 * @return array<int, array{msgid: string, context: string, reason: string}>
 */
function mhmrentiva_find_untranslated_entries(string $path, int &$scanned = 0): array
{
    $scanned  = 0;
    $contents = file_get_contents($path);
    if ($contents === false) {
        return [];
    }

    $findings = [];
    $nplurals = 2;

    foreach (mhmrentiva_po_entries($contents) as $entry) {
        // The header is the entry whose JOINED msgid is empty. A multi-line
        // msgid also opens with `msgid ""`, which is why this is judged after
        // the entry has been gathered and not on its first line.
        if ($entry['msgid'] === '' && $entry['context'] === '') {
            if (preg_match('/nplurals\s*=\s*(\d+)/', $entry['msgstr'], $np) === 1 && (int) $np[1] > 0) {
                $nplurals = (int) $np[1];
            }
            continue;
        }

        ++$scanned;

        $reason = null;

        if (! $entry['has_msgstr']) {
            $reason = 'missing_msgstr';
        } elseif ($entry['plural']) {
            for ($i = 0; $i < $nplurals; $i++) {
                if (! array_key_exists($i, $entry['forms'])) {
                    $reason = 'missing_plural_form';
                    break;
                }
                if ($entry['forms'][ $i ] === '') {
                    $reason = 'empty';
                    break;
                }
            }
        } elseif ($entry['msgstr'] === '') {
            $reason = 'empty';
        }

        if ($reason === null && $entry['fuzzy']) {
            $reason = 'fuzzy';
        }

        if ($reason !== null) {
            $findings[] = [
                'msgid'   => $entry['msgid'],
                'context' => $entry['context'],
                'reason'  => $reason,
            ];
        }
    }

    return $findings;
}

/**
 * Where the template of a catalog lives: languages/<domain>.pot beside it.
 *
 * The domain is the catalog's file name without its -<locale>.po tail
 * (mhm-rentiva-tr_TR.po -> mhm-rentiva.pot); a name with no locale tail is
 * its own domain (clean.po -> clean.pot).
 *
 * @return string|null Path of the template, or null when there is none.
 */
function mhmrentiva_template_for_catalog(string $catalog): ?string
{
    // A name without a locale tail (clean.po) is its own domain: clean.pot.
    $domain = preg_match('/^(.+)-[a-z]{2,3}(?:[_-][A-Za-z0-9]+)*\.po$/', basename($catalog), $m) === 1
        ? $m[1]
        : preg_replace('/\.po$/', '', basename($catalog));

    $pot = dirname($catalog) . '/' . $domain . '.pot';

    return is_file($pot) ? $pot : null;
}

/**
 * Compare a catalog with its template by (msgctxt, msgid).
 *
 * Header entries and obsolete (#~) entries take no part, on either side.
 *
 * @param string $catalog  The .po.
 * @param string $template The .pot.
 * @return array<int, array{msgid: string, context: string, reason: string}>
 *         missing_from_catalog first (template order), then not_in_template.
 */
function mhmrentiva_find_catalog_drift(string $catalog, string $template): array
{
    $keys = static function (string $path): array {
        $contents = file_get_contents($path);
        $out      = [];
        if ($contents === false) {
            return $out;
        }
        foreach (mhmrentiva_po_entries($contents) as $entry) {
            if ($entry['msgid'] === '' && $entry['context'] === '') {
                continue;
            }
            $out[ $entry['context'] . "\x04" . $entry['msgid'] ] = [
                'msgid'   => $entry['msgid'],
                'context' => $entry['context'],
            ];
        }
        return $out;
    };

    $have = $keys($catalog);
    $want = $keys($template);

    $findings = [];
    foreach ($want as $key => $entry) {
        if (! isset($have[ $key ])) {
            $findings[] = $entry + [ 'reason' => 'missing_from_catalog' ];
        }
    }
    foreach ($have as $key => $entry) {
        if (! isset($want[ $key ])) {
            $findings[] = $entry + [ 'reason' => 'not_in_template' ];
        }
    }

    return $findings;
}

/**
 * CLI entry point.
 *
 * Guarded against the resolved entry script so the PHPUnit gate -- and
 * check-i18n-placeholders.php, which require()s this file for its reader -- can
 * load the functions above without the scan running and calling exit().
 */
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $args       = array_slice($argv, 1);
    $plugin_dir = dirname(__DIR__);
    $catalogs   = [];

    for ($i = 0, $n = count($args); $i < $n; $i++) {
        if ($args[ $i ] === '--plugin-dir') {
            if (! isset($args[ $i + 1 ])) {
                fwrite(STDERR, "[ERROR] --plugin-dir bir dizin bekliyor.\n");
                exit(2);
            }
            $plugin_dir = rtrim($args[ ++$i ], '/\\');
            continue;
        }
        $catalogs[] = $args[ $i ];
    }

    $explicit = $catalogs !== [];

    if ($catalogs === []) {
        $catalogs = glob($plugin_dir . '/languages/*.po') ?: [];
    }

    if ($catalogs === []) {
        fwrite(STDERR, "[ERROR] Taranacak katalog bulunamadi: {$plugin_dir}/languages/*.po\n");
        exit(2);
    }

    $labels = [
        'empty'               => 'BOS',
        'missing_msgstr'      => 'MSGSTR YOK',
        'missing_plural_form' => 'COGUL FORM EKSIK',
        'fuzzy'               => 'FUZZY (tahmin, gozden gecirilmemis)',
        'missing_from_catalog' => 'KATALOGDA YOK (sablonda var)',
        'not_in_template'      => 'SABLONDA YOK (katalogda fazla)',
    ];

    $total_findings = 0;
    $total_scanned  = 0;
    $no_template    = [];

    foreach ($catalogs as $catalog) {
        if (! is_file($catalog)) {
            fwrite(STDERR, "[ERROR] Katalog diskte yok: {$catalog}\n");
            exit(2);
        }

        $scanned  = 0;
        $findings = mhmrentiva_find_untranslated_entries($catalog, $scanned);
        $total_scanned += $scanned;

        $template = mhmrentiva_template_for_catalog($catalog);
        $drift    = [];
        if ($template !== null) {
            if (! is_readable($template)) {
                fwrite(STDERR, "[ERROR] Sablon okunamadi: {$template}\n");
                exit(2);
            }
            $drift = mhmrentiva_find_catalog_drift($catalog, $template);
        } else {
            $no_template[] = basename($catalog);
        }

        $untranslated = count($findings);
        $findings     = array_merge($findings, $drift);

        printf("%s · incelenen girdi: %d · cevrilmemis: %d", basename($catalog), $scanned, $untranslated);
        if ($template !== null) {
            printf(" · sablon: %s · katalogda eksik/fazla: %d", basename($template), count($drift));
        }
        echo "\n";
        if ($template === null) {
            echo "  SABLON YOK            .pot katalogun yaninda bulunamadi; eksik/fazla girdi taranmadi\n";
        }

        foreach ($findings as $f) {
            $total_findings++;
            $shown = strlen($f['msgid']) > 120 ? substr($f['msgid'], 0, 117) . '...' : $f['msgid'];
            printf(
                "  %-20s %s%s\n",
                $labels[ $f['reason'] ] ?? $f['reason'],
                $f['context'] !== '' ? '[' . $f['context'] . '] ' : '',
                $shown
            );
        }
    }

    if ($total_findings > 0) {
        printf("\n%d bulgu (cevrilmemis, katalogda eksik ya da sablonda olmayan girdi). WordPress bunlari kaynak dilde (ya da tahmin olarak) gosterir.\n", $total_findings);
        exit(1);
    }

    if ($no_template !== [] && ! $explicit) {
        fprintf(STDERR, "\n[ERROR] Sablonu bulunamayan katalog (eksik/fazla girdi taranamadi): %s\n", implode(', ', $no_template));
        exit(2);
    }

    printf("\n[OK] %d girdinin hepsi cevrilmis.\n", $total_scanned);
    if ($no_template !== []) {
        printf("[UYARI] Sablonu bulunamayan katalog (eksik/fazla girdi taranmadi): %s\n", implode(', ', $no_template));
    }
    exit(0);
}

<?php
/**
 * The changelog section of readme.txt stays below the WordPress.org limit.
 *
 * WordPress.org cuts a section after 5000 words, and Plugin Check only warns
 * (issue #457). The limit here is lower, so that one more release fits. Move
 * the oldest entries to docs/changelog.md when this fails.
 */

$changelog_words = static function ($readme) {
    if (1 !== preg_match('/^== Changelog ==$(.*?)(?=^== |\z)/ms', $readme, $found)) {
        return -1;
    }
    return count(preg_split('/\s+/', $found[1], -1, PREG_SPLIT_NO_EMPTY));
};
$changelog_limit = 4200;
$changelog_readme = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');
$changelog_count = $changelog_words($changelog_readme);
expect('the changelog section of readme.txt has words', $changelog_count > 100, true);
expect('it has at most ' . $changelog_limit . ' words, now ' . $changelog_count, $changelog_count <= $changelog_limit, true);
$changelog_long = str_replace("== Changelog ==\n", "== Changelog ==\n" . str_repeat('word ', $changelog_limit), $changelog_readme);
expect('a section that is too long is seen', $changelog_words($changelog_long) > $changelog_limit, true);

// Every version is in one of the two files, and in one only.
$changelog_old = (string) file_get_contents(dirname(__DIR__) . '/docs/changelog.md');
preg_match('/^== Changelog ==$(.*?)(?=^== |\z)/ms', $changelog_readme, $changelog_section);
preg_match_all('/^= (\d+\.\d+\.\d+) =$/m', $changelog_section[1] ?? '', $changelog_new_versions);
preg_match_all('/^## (\d+\.\d+\.\d+)$/m', $changelog_old, $changelog_old_versions);
expect('readme.txt links to the older entries', strpos($changelog_section[1] ?? '', '/docs/changelog.md)') !== false, true);
expect('the older file has entries', count($changelog_old_versions[1]) >= 22, true);
expect('no version is in both files', array_values(array_intersect($changelog_new_versions[1], $changelog_old_versions[1])), array());

// No section of readme.txt is over the limit of the WordPress.org page
// (issue #510). The parser there cuts a section after 2500 words, and the FAQ
// and the changelog after 5000. It adds a section with another title to the
// description, and it counts the description with that text.
$readme_words = static function ($readme) {
    $expected = array('description', 'installation', 'faq', 'screenshots', 'changelog', 'upgrade_notice');
    $aliases = array('frequently_asked_questions' => 'faq', 'change_log' => 'changelog', 'screenshot' => 'screenshots');
    $sections = array('other_notes' => '');
    $name = '';
    foreach (preg_split('/\R/', $readme) as $line) {
        // "== Title ==" or "## Title" starts a section. "=== Name ===" is the title of the file.
        if (1 === preg_match('/^\s*(==(?!=)|##(?!#))/', $line)) {
            $title = trim($line, "#= \t");
            $name = strtolower(str_replace(' ', '_', $title));
            $name = $aliases[$name] ?? $name;
            if (!in_array($name, $expected, true)) {
                $name = 'other_notes';
                $sections[$name] .= ' <h3>' . $title . '</h3> ';
            }
            continue;
        }
        if ('' !== $name) {
            $sections[$name] = ($sections[$name] ?? '') . $line . "\n";
        }
    }
    $sections['description'] = ($sections['description'] ?? '') . "\n" . $sections['other_notes'];
    unset($sections['other_notes']);
    return array_map(static function ($text) {
        return count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
    }, $sections);
};
$readme_limits = array('description' => 2500, 'installation' => 2500, 'faq' => 5000, 'changelog' => 5000);
$readme_counts = $readme_words($changelog_readme);
foreach ($readme_limits as $readme_section => $readme_limit) {
    $readme_count = $readme_counts[$readme_section] ?? 0;
    expect('readme.txt has a ' . $readme_section . ' section', $readme_count > 100, true);
    expect('the ' . $readme_section . ' section has at most ' . $readme_limit . ' words, now ' . $readme_count, $readme_count <= $readme_limit, true);
}
$readme_more = str_replace("== External services ==\n", "== External services ==\n" . str_repeat('word ', 2500), $changelog_readme);
expect('words in another section count for the description', $readme_words($readme_more)['description'] > 2500, true);

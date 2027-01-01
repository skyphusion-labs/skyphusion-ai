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

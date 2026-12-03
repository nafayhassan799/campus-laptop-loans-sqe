<?php

use SebastianBergmann\CodeCoverage\CodeCoverage;

require __DIR__.'/../../vendor/autoload.php';

$report = require '/evidence/coverage.cov';
if (! $report instanceof CodeCoverage) {
    throw new RuntimeException('The PHPUnit coverage report is missing or invalid.');
}

/**
 * Every scoped server-side business-logic method must reach 100% statement
 * and branch coverage. Branches of closures defined inside a method (the
 * locked checkout and check-in transactions) count toward that method.
 */
$targets = [
    'app/Models/Asset.php' => ['availableForCheckout', 'checkOut'],
    'app/Http/Requests/AssetCheckoutRequest.php' => ['rulesArray'],
    'app/Http/Controllers/Api/AssetsController.php' => ['checkout', 'checkin'],
    'app/Policies/CheckoutablePermissionsPolicy.php' => ['checkout', 'checkin'],
];

/**
 * PHP 8.4+ compiles an unqualified call to these built-ins inside a namespace
 * into JMP_FRAMELESS: one path calls a same-named namespaced function if one
 * exists, the other calls the built-in. No namespaced copy exists in this
 * application, so the first path is compiler-generated and unreachable.
 * tests/team/white-box-evidence.md reproduces this with a standalone probe.
 */
$framelessBuiltins = ['strpos', 'str_contains', 'str_starts_with', 'str_ends_with', 'in_array',
    'substr', 'implode', 'min', 'max', 'trim', 'ltrim', 'rtrim', 'strtr', 'str_replace',
    'preg_match', 'preg_replace', 'array_key_exists', 'class_exists', 'dirname', 'basename'];
$framelessCall = '/(?<![\\\\\w>:$])('.implode('|', $framelessBuiltins).')\s*\(/';

/**
 * Removes unhit branches that are the namespaced half of a JMP_FRAMELESS pair
 * whose built-in half was executed.
 *
 * @param  array<int, array{hit: bool|int, line_start: int, out: array<int, int>}>  $branches
 * @param  array<int, string>  $source
 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{branch: int, line: int, reason: string}>}
 */
function withoutFramelessFallbacks(array $branches, array $source, string $framelessCall): array
{
    $excluded = [];
    foreach ($branches as $id => $branch) {
        if ($branch['hit'] || ! preg_match($framelessCall, $source[$branch['line_start'] - 1] ?? '')) {
            continue;
        }
        foreach ($branches as $parent) {
            $out = $parent['out'] ?? [];
            if (count($out) !== 2 || ! in_array($id, $out, true)) {
                continue;
            }
            $sibling = array_values(array_diff($out, [$id]))[0];
            if ($branches[$sibling]['hit'] ?? false) {
                $excluded[] = ['branch' => $id, 'line' => $branch['line_start'],
                    'reason' => 'compiler-generated namespaced fallback for a frameless built-in call'];
                unset($branches[$id]);
                break;
            }
        }
    }

    return [$branches, $excluded];
}

$data = $report->getData();
$results = [];
$passed = true;

foreach ($targets as $file => $methods) {
    $absolutePath = realpath(__DIR__.'/../../'.$file);
    $functions = $data->functionCoverage()[$absolutePath] ?? [];
    $fileLines = $data->lineCoverage()[$absolutePath] ?? [];
    $source = file($absolutePath);

    foreach ($methods as $method) {
        $matching = array_filter($functions, static fn ($name) => str_ends_with($name, '->'.$method)
            || str_ends_with($name, '::'.$method), ARRAY_FILTER_USE_KEY);
        $branches = reset($matching)['branches'] ?? [];
        if ($branches === []) {
            throw new RuntimeException("No Xdebug branch data for {$file}::{$method}.");
        }
        $start = min(array_column($branches, 'line_start'));
        $end = max(array_column($branches, 'line_end'));

        [$branches, $excluded] = withoutFramelessFallbacks($branches, $source, $framelessCall);

        foreach ($functions as $name => $function) {
            $closureBranches = $function['branches'] ?? [];
            if (str_contains($name, '{closure') && $closureBranches !== []
                && min(array_column($closureBranches, 'line_start')) >= $start
                && max(array_column($closureBranches, 'line_end')) <= $end) {
                [$closureBranches, $closureExcluded] = withoutFramelessFallbacks($closureBranches, $source, $framelessCall);
                $excluded = array_merge($excluded, $closureExcluded);
                foreach ($closureBranches as $id => $branch) {
                    $branches[$name.'#'.$id] = $branch;
                }
            }
        }

        $statements = array_filter($fileLines, static fn ($hits, $line) => is_array($hits)
            && $line >= $start && $line <= $end, ARRAY_FILTER_USE_BOTH);
        $lineHits = count(array_filter($statements));
        $branchHits = count(array_filter(array_column($branches, 'hit')));
        $results[] = [
            'file' => $file, 'method' => $method,
            'lines_hit' => $lineHits, 'lines_total' => count($statements),
            'branches_hit' => $branchHits, 'branches_total' => count($branches),
            'excluded_branches' => $excluded,
            'required_complete' => true,
        ];
        if ($lineHits !== count($statements) || $branchHits !== count($branches)) {
            $passed = false;
        }
    }
}

file_put_contents('/evidence/scoped-coverage.json', json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
foreach ($results as $method) {
    printf("%s::%s lines %d/%d branches %d/%d%s\n", $method['file'], $method['method'],
        $method['lines_hit'], $method['lines_total'], $method['branches_hit'], $method['branches_total'],
        $method['excluded_branches'] === [] ? '' : ' (excluded '.count($method['excluded_branches']).' compiler branch)');
}
exit($passed ? 0 : 1);

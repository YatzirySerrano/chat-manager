<?php

namespace App\Support\Sheets;

use Illuminate\Support\Str;

/**
 * How the team lays out a monthly tab: each day has a block per branch and,
 * inside it, rows prepared per analyst (FECHA, SEM., SUCURSAL, ANALISTA and
 * FILA CERO filled, the client empty), each analyst with her color and her
 * filter. A request goes to an empty prepared row of its day, branch and
 * analyst; when she has none left, a row is inserted right after her last
 * one (it inherits that row's color), never at the end of the tab.
 *
 * Analysts and branches are written as the tab spells them («Wendy💕» →
 * «WENDY J FLORES TELLEZ», «CORDOBA» → «Córdoba»), so the filters see them.
 */
final class SheetLayout
{
    /** Short names of a branch as the team types them. */
    private const BRANCH_ALIASES = ['SLP' => 'SANLUISPOTOSI'];

    /** @var array<string, array{name: string, tokens: list<string>, count: int}> */
    private array $analysts = [];

    /** Normalized branch => [spelling => count]. @var array<string, array<string, int>> */
    private array $branches = [];

    /**
     * @param  array<int, array{day: int|null, branch: string, client: string, analyst: string, key: string}>  $rows  row number => cells
     * @param  array<string, string>  $aliases  app name (normalized) => analyst as the tab spells her
     */
    public function __construct(private array $rows, private array $aliases = [])
    {
        ksort($this->rows);

        foreach ($this->rows as $cells) {
            $name = self::name($cells['analyst']);

            if ($name !== '') {
                $this->analysts[$name] ??= ['name' => $cells['analyst'], 'tokens' => explode(' ', $name), 'count' => 0, 'spellings' => []];
                $this->analysts[$name]['count']++;
                // Written exactly as the tab spells it most often («ALEJANDRA ROSAS » keeps its space), so the filter shows one value.
                $spellings = &$this->analysts[$name]['spellings'];
                $spellings[$cells['analyst']] = ($spellings[$cells['analyst']] ?? 0) + 1;
                arsort($spellings);
                $this->analysts[$name]['name'] = (string) array_key_first($spellings);
                unset($spellings);
            }

            $branch = self::branchKey($cells['branch']);

            if ($branch !== '') {
                $spelling = trim($cells['branch']);
                $this->branches[$branch][$spelling] = ($this->branches[$branch][$spelling] ?? 0) + 1;
            }
        }
    }

    /** «  Wendy💕 » → «WENDY»; «Ángeles Sotelo» → «ANGELES SOTELO». */
    public static function name(string $name): string
    {
        return trim((string) preg_replace('/[^A-Z]+/', ' ', Str::upper(Str::ascii($name))));
    }

    private static function branchKey(string $branch): string
    {
        $key = str_replace(' ', '', self::name($branch));

        return self::BRANCH_ALIASES[$key] ?? $key;
    }

    /**
     * The analyst as the tab spells her: the name with the most matching
     * words (the first one equal or a letter apart, the rest by their
     * start: «LETICIA C.» → «LETICIA CABALLERO GONZALEZ»), the fullest and
     * most used when several match. The app's name when none does.
     */
    public function analyst(string $appName): string
    {
        $wanted = self::name($appName);

        if ($wanted === '') {
            return $appName;
        }

        if (isset($this->aliases[$wanted])) {
            $target = self::name($this->aliases[$wanted]);

            return $this->analysts[$target]['name'] ?? $this->aliases[$wanted];
        }

        $tokens = explode(' ', $wanted);
        $best = null;
        $bestRank = null;

        foreach ($this->analysts as $candidate) {
            $score = self::score($tokens, $candidate['tokens']);

            if ($score === 0) {
                continue;
            }

            $rank = [$score, count($candidate['tokens']), $candidate['count']];

            if ($bestRank === null || $rank > $bestRank) {
                [$best, $bestRank] = [$candidate['name'], $rank];
            }
        }

        return $best ?? $appName;
    }

    /**
     * @param  list<string>  $wanted
     * @param  list<string>  $tokens
     */
    private static function score(array $wanted, array $tokens): int
    {
        $first = array_shift($wanted);
        $matched = array_filter($tokens, fn (string $token): bool => $token === $first || (strlen($first) >= 5 && levenshtein($token, $first) <= 1));

        if ($matched === []) {
            return 0;
        }

        $score = 1;

        foreach ($wanted as $word) {
            foreach ($tokens as $token) {
                if (str_starts_with($token, $word) || (strlen($word) >= 5 && levenshtein($token, $word) <= 1)) {
                    $score++;

                    continue 2;
                }
            }

            return 0;
        }

        return $score;
    }

    /** The branch as the tab spells it most often; the app's spelling when the tab has no such branch. */
    public function branch(string $appBranch): string
    {
        $key = $this->branchGroup($appBranch);

        if ($key === null) {
            return $appBranch;
        }

        $spellings = $this->branches[$key];
        arsort($spellings);

        return (string) array_key_first($spellings);
    }

    private function branchGroup(string $branch): ?string
    {
        $key = self::branchKey($branch);

        if ($key === '') {
            return null;
        }

        if (isset($this->branches[$key])) {
            return $key;
        }

        foreach (array_keys($this->branches) as $known) {
            if (strlen($key) >= 6 && levenshtein($known, $key) <= 2) {
                return $known;
            }
        }

        return null;
    }

    /**
     * The first prepared row of that day, analyst and branch (client and
     * key empty); any branch of hers that day when the request has none.
     *
     * @param  list<int>  $taken  rows already planned in this run
     */
    public function placeholder(int $day, string $analyst, string $branch, array $taken = []): ?int
    {
        $name = self::name($analyst);
        $group = $this->branchGroup($branch);

        foreach ($this->rows as $row => $cells) {
            if ($cells['day'] === $day && $cells['client'] === '' && $cells['key'] === '' && ! in_array($row, $taken, true)
                && self::name($cells['analyst']) === $name
                && ($group === null || self::branchKey($cells['branch']) === $group || $this->branchGroup($cells['branch']) === $group)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The row a new one goes right after: the last of that analyst in that
     * branch that day, else the last of the branch, of the analyst, of the
     * day; null when the tab has nothing of that day.
     */
    public function anchor(int $day, string $analyst, string $branch): ?int
    {
        $name = self::name($analyst);
        $group = $this->branchGroup($branch);
        $last = ['both' => null, 'branch' => null, 'analyst' => null, 'day' => null];

        foreach ($this->mainRun($day) ?? [] as $row) {
            $cells = $this->rows[$row];
            $sameBranch = $group !== null && $this->branchGroup($cells['branch']) === $group;
            $sameAnalyst = $name !== '' && self::name($cells['analyst']) === $name;

            $last['day'] = $row;
            $last['branch'] = $sameBranch ? $row : $last['branch'];
            $last['analyst'] = $sameAnalyst ? $row : $last['analyst'];
            $last['both'] = $sameBranch && $sameAnalyst ? $row : $last['both'];
        }

        return $last['both'] ?? $last['branch'] ?? $last['analyst'] ?? $last['day'];
    }

    /**
     * Whether a row is outside its day's block (written at the end of the
     * tab, away from the rest of that day).
     */
    public function misplaced(int $row): bool
    {
        $day = $this->rows[$row]['day'] ?? null;

        if ($day === null) {
            return false;
        }

        $run = $this->mainRun($day);

        return $run !== null && ! in_array($row, $run, true);
    }

    /**
     * Rows left away from their day's block whose client is already in
     * that block (the copies left at the end of the tab): safe to delete.
     *
     * @return list<int>
     */
    public function strays(): array
    {
        $strays = [];

        foreach ($this->rows as $row => $cells) {
            if ($cells['client'] === '' || ! $this->misplaced($row)) {
                continue;
            }

            foreach ($this->mainRun((int) $cells['day']) ?? [] as $other) {
                $name = $this->rows[$other]['client'];

                if ($name !== '' && ($name === $cells['client'] || (min(strlen($name), strlen($cells['client'])) >= 8 && levenshtein($name, $cells['client']) <= 2))) {
                    $strays[] = $row;

                    break;
                }
            }
        }

        return $strays;
    }

    /**
     * First and last row of that day's block, for diagnostics.
     *
     * @return array{0: int, 1: int}|null
     */
    public function block(int $day): ?array
    {
        $run = $this->mainRun($day);

        return $run === null ? null : [$run[0], $run[count($run) - 1]];
    }

    /** @return array<string, mixed>|null */
    public function row(int $row): ?array
    {
        return $this->rows[$row] ?? null;
    }

    /** @return list<int> */
    public function find(string $client): array
    {
        $wanted = trim($client);

        return array_values(array_keys(array_filter($this->rows, fn (array $cells): bool => $wanted !== '' && str_contains($cells['client'], $wanted))));
    }

    /**
     * The longest stretch of consecutive rows of that day: the day's block.
     *
     * @return list<int>|null
     */
    private function mainRun(int $day): ?array
    {
        $best = null;
        $current = [];
        $previous = null;

        foreach ($this->rows as $row => $cells) {
            if ($cells['day'] === $day && ($previous === null || $row === $previous + 1) && $current !== []) {
                $current[] = $row;
            } elseif ($cells['day'] === $day) {
                $current = [$row];
            } else {
                $current = [];
            }

            $previous = $row;

            if ($current !== [] && ($best === null || count($current) > count($best))) {
                $best = $current;
            }
        }

        return $best;
    }
}

<?php

declare(strict_types=1);

namespace FinePrint\Writer;

use FinePrint\Exceptions\ImageException;
use FinePrint\Writer\Images\Image;

/**
 * Heuristic repair of near-miss agent output, applied by
 * {@see \FinePrint\Agent::validateAndRepair()} when strict validation fails.
 *
 * last-word's repairs (bare strings wrapped, `"text"` shorthand turned into
 * runs, heading levels clamped, unknown blocks dropped), plus the PDF ones:
 *
 *   - a link with a scheme a PDF from this writer cannot carry is REMOVED and
 *     its text kept. It is never rewritten into something that looks safe.
 *   - text under 1pt is raised to 1pt (smaller reads as hidden text)
 *   - a chart block is dropped, with a note saying to tabulate it
 *   - an image that cannot be embedded is dropped
 *   - margins that leave no text area are reset to one inch
 *   - tracked changes (`revision`) are ACCEPTED, as Word's Accept All does:
 *     deleted and moved-from runs dropped, inserted, moved-to and reformatted
 *     runs kept; a deleted paragraph mark joins its paragraph to the next one
 *     ({@see blocks()}); a deleted list item, table row or other block goes, a
 *     deleted cell is emptied. A change whose kind cannot be read is treated
 *     as a deletion (last-word-ui's fail-safe). Revisions are never drawn.
 *
 * Then any optional property still invalid is removed. Every change is
 * reported, so the agent learns what it got wrong.
 */
final class Repairer
{
    /** Optional keys that may be removed when invalid. */
    private const OPTIONAL = [
        'align', 'spaceBefore', 'spaceAfter', 'lineHeight', 'indentLeft', 'indentRight', 'keepNext', 'shading',
        'borders', 'ordered', 'width', 'widths', 'cellPadding', 'padding', 'valign', 'colSpan', 'rowSpan',
        'header', 'language', 'widthPx', 'heightPx', 'alt', 'bold', 'italic', 'underline', 'strike', 'code',
        'smallCaps', 'link', 'color', 'highlight', 'size', 'font', 'letterSpacing', 'title', 'defaultFont',
        'defaultSize', 'page', 'margins', 'orientation', 'footer', 'left', 'right', 'center', 'top', 'bottom',
        'insideH', 'insideV', 'style', 'background', 'border', 'inset', 'firstHeader', 'firstFooter', 'evenHeader', 'evenFooter',
        'meta', 'author',
    ];

    /** The note prefix for a tracked change whose kind cannot be read, which is accepted as a deletion. */
    private const UNREADABLE = 'could not read the tracked change, so treated it as a deletion (fail-safe)';

    /** @var list<array{path: string, message: string}> */
    private array $notes = [];

    /** 'body', 'band' or 'footnote': where blocks are being repaired, and so what may stay. */
    private string $context = 'body';

    public function __construct(private readonly int $maxImagePixels = Image::MAX_PIXELS) {}

    /**
     * @param  array<string, mixed>  $doc
     * @return array{doc: array<string, mixed>, notes: list<array{path: string, message: string}>}
     */
    public function repair(array $doc): array
    {
        $this->notes = [];
        $this->context = 'body';

        if (is_array($doc['meta'] ?? null) && array_key_exists('title', $doc['meta'])) {
            // Before the title check below, so a moved one is judged like any other.
            if (! array_key_exists('title', $doc) && is_string($doc['meta']['title'])) {
                $doc['title'] = $doc['meta']['title'];
                $this->note('meta.title', 'moved meta.title to the top-level "title"');
            } else {
                $this->note('meta.title', 'dropped meta.title: the document title is the top-level "title"');
            }
            unset($doc['meta']['title']);
        }
        if (array_key_exists('title', $doc) && ! is_string($doc['title'])) {
            if (is_scalar($doc['title'])) {
                $doc['title'] = (string) $doc['title'];
                $this->note('title', 'coerced non-string title to string');
            } else {
                unset($doc['title']);
                $this->note('title', 'dropped non-string title');
            }
        }
        if (isset($doc['defaultSize']) && (is_int($doc['defaultSize']) || is_float($doc['defaultSize']))) {
            $doc['defaultSize'] = $this->clampSize($doc['defaultSize'], 'defaultSize');
        }
        if (! isset($doc['blocks']) || ! is_array($doc['blocks']) || ! array_is_list($doc['blocks'])) {
            $doc['blocks'] = [];
            $this->note('blocks', 'defaulted missing/invalid "blocks" to []');
        }
        $doc['blocks'] = $this->blocks($doc['blocks'], 'blocks');
        if (is_array($doc['page'] ?? null)) {
            $doc['page'] = $this->pageSettings($doc['page'], 'page');
        }

        // Whatever is still wrong: remove optional properties, one pass.
        $validator = new Validator($this->maxImagePixels);
        foreach ($validator->validate($doc) as $error) {
            if ($this->dropPath($doc, $error['path'])) {
                $this->note($error['path'], 'removed: '.$error['message']);
            }
        }

        return ['doc' => $doc, 'notes' => $this->notes];
    }

    /**
     * A page object's bands: a blocks band keeps its blocks, repaired under a
     * band's rules, and loses any one-line keys mixed in with them. Everything
     * else is left to the validation pass, which removes what is still invalid.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function pageSettings(array $page, string $path): array
    {
        foreach (Schema::PAGE_BANDS as $kind) {
            $band = $page[$kind] ?? null;
            if (! is_array($band) || ! is_array($band['blocks'] ?? null) || ! array_is_list($band['blocks'])) {
                continue;
            }
            $mixed = array_values(array_intersect(['left', 'center', 'right', 'size', 'color'], array_keys($band)));
            if ($mixed !== []) {
                $this->note("{$path}.{$kind}", 'removed '.implode(', ', $mixed).': a band is either one line or blocks, and this one has blocks');
                $band = ['blocks' => $band['blocks']];
            }
            [$outer, $this->context] = [$this->context, 'band'];
            $band['blocks'] = $this->blocks($band['blocks'], "{$path}.{$kind}.blocks");
            $this->context = $outer;
            $page[$kind] = $band;
        }

        return $page;
    }

    /**
     * A page break. `page` stays, and page keys typed on the break itself move
     * into it: rewriting a break to bare `{type}` would silently undo the
     * orientation change and still report success.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private function pageBreak(array $block, string $path): array
    {
        $page = $block['page'] ?? null;
        $moved = [];
        foreach (Schema::PAGE_KEYS as $key) {
            if (! array_key_exists($key, $block)) {
                continue;
            }
            if (is_array($page) && array_key_exists($key, $page)) {
                $this->note("{$path}.{$key}", "dropped {$key} from the break: its page already says what it is");

                continue;
            }
            $moved[$key] = $block[$key];
            $this->note("{$path}.{$key}", "moved {$key} into the break's \"page\": a break's page settings go there");
        }
        if ($moved !== []) {
            $page = is_array($page) ? $page + $moved : $moved;
        }
        if ($page === null) {
            return ['type' => 'pageBreak'];
        }

        return ['type' => 'pageBreak', 'page' => is_array($page) ? $this->pageSettings($page, "{$path}.page") : $page];
    }

    /**
     * A list of blocks. Tracked changes on a block are accepted here, because a
     * deleted paragraph mark reaches the NEXT block: what is left of a paragraph
     * or heading whose mark is deleted joins the start of the next paragraph or
     * heading in the same list, which keeps its own properties (its mark is the
     * one that survives), as Word's Accept All does. With no paragraph or heading
     * next (the end of the list, a table, a list...) the block is removed, and
     * the note says how many runs went with it. A dropped block in between does
     * not count as next.
     *
     * @param  list<mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    private function blocks(array $blocks, string $path): array
    {
        $out = [];
        /** @var array{path: string, what: string, prefix: string, runs: list<array<string, mixed>>}|null $pending a block whose mark was deleted */
        $pending = null;
        foreach ($blocks as $i => $block) {
            $at = "{$path}[{$i}]";
            $markDeleted = false;
            $markPrefix = '';
            if (is_array($block) && array_key_exists('revision', $block)) {
                $type = is_string($block['type'] ?? null) ? $block['type'] : null;
                $paragraph = in_array($type, ['paragraph', 'heading'], true);
                $what = $paragraph ? $type : ($type === null ? 'block' : "{$type} block");
                [$block, $deleted, $unreadable] = $this->acceptRevision($block, $at, $what);
                if ($deleted && ! $paragraph) {
                    $this->note("{$at}.revision", ($unreadable ? self::UNREADABLE : 'accepted a tracked deletion').": dropped the {$what}");

                    continue;
                }
                $markDeleted = $deleted;
                $markPrefix = $unreadable ? self::UNREADABLE : 'accepted a deleted paragraph mark';
            }
            $repaired = $this->block($block, $at);
            if ($repaired === null) {
                continue;
            }
            if ($pending !== null) {
                if (in_array($repaired['type'] ?? null, ['paragraph', 'heading'], true)) {
                    $repaired['runs'] = array_merge($pending['runs'], $repaired['runs'] ?? []);
                    $n = count($pending['runs']);
                    $this->note($pending['path'], $n === 0
                        ? "{$pending['prefix']}: nothing was left of the {$pending['what']}, so it is gone"
                        : "{$pending['prefix']}: joined what is left of the {$pending['what']} ({$this->runCount($n)}) to the start of the next one");
                } else {
                    $this->stranded($pending);
                }
                $pending = null;
            }
            if ($markDeleted) {
                $pending = ['path' => "{$at}.revision", 'what' => $repaired['type'], 'prefix' => $markPrefix, 'runs' => $repaired['runs'] ?? []];

                continue;
            }
            $out[] = $repaired;
        }
        if ($pending !== null) {
            $this->stranded($pending);
        }

        return $out;
    }

    /** @param array{path: string, what: string, prefix: string, runs: list<array<string, mixed>>} $pending */
    private function stranded(array $pending): void
    {
        $n = count($pending['runs']);
        $this->note($pending['path'], $n === 0
            ? "{$pending['prefix']}: removed the {$pending['what']}, which had no text left"
            : "{$pending['prefix']}: removed the {$pending['what']} and its {$this->runCount($n)}, as no paragraph or heading follows it to merge into");
    }

    private function runCount(int $n): string
    {
        return $n === 1 ? '1 run' : "{$n} runs";
    }

    /**
     * Accept the tracked change on a block, list item, table row or cell: the
     * key is removed, and `deleted` says the node itself was deleted, for the
     * caller to act on and report (kept kinds are noted here). A change whose
     * kind cannot be read ({@see Schema::revisionKind()}) is treated as a
     * deletion, `unreadable` true, as last-word-ui's fail-safe does: dropping
     * text that should stay is recoverable from the source, printing deleted
     * text is not.
     *
     * @param  array<mixed>  $node
     * @return array{0: array<mixed>, 1: bool, 2: bool}
     */
    private function acceptRevision(array $node, string $path, string $what): array
    {
        $revision = $node['revision'];
        $kind = Schema::revisionKind($revision);
        if ($revision === null) {
            unset($node['revision']);
            $this->note("{$path}.revision", 'removed an empty "revision"');

            return [$node, false, false];
        }
        unset($node['revision']);
        if ($kind === null || in_array($kind, Schema::REVISION_DELETED, true)) {
            return [$node, true, $kind === null];
        }
        $this->note("{$path}.revision", 'accepted a '.self::changeName($kind)." of the {$what}: removed \"revision\"");

        return [$node, false, false];
    }

    private static function changeName(string $kind): string
    {
        return match ($kind) {
            'insert' => 'tracked insertion',
            'delete' => 'tracked deletion',
            'format' => 'tracked formatting change',
            default => 'tracked move',
        };
    }

    /** @return array<string, mixed>|null null drops the block */
    private function block(mixed $block, string $path): ?array
    {
        if (is_string($block)) {
            $this->note($path, 'coerced bare string block to a paragraph');

            return ['type' => 'paragraph', 'runs' => [['text' => $block]]];
        }
        if (! is_array($block)) {
            $this->note($path, 'dropped non-object block ('.get_debug_type($block).')');

            return null;
        }
        $type = $block['type'] ?? null;
        if (! is_string($type)) {
            if (isset($block['runs']) || isset($block['text'])) {
                $block['type'] = $type = 'paragraph';
                $this->note("{$path}.type", 'defaulted missing block type to "paragraph"');
            } else {
                $this->note($path, 'dropped block without a usable "type"');

                return null;
            }
        }
        if ($this->context !== 'body' && in_array($type, $this->context === 'band' ? Schema::BAND_REFUSED_TYPES : Schema::FOOTNOTE_REFUSED_TYPES, true)) {
            $where = $this->context === 'band' ? 'a header or footer' : 'a footnote';
            $this->note("{$path}.type", "dropped a {$type} block: {$where} cannot hold one");

            return null;
        }
        if ($type === 'portable') {
            // Content that expanded is already gone; what is left did not
            // validate, and is refused rather than guessed at or dropped.
            return $block;
        }
        if ($type === 'chart') {
            $this->note("{$path}.type", 'dropped a chart block: charts are not drawn in a PDF yet, so put its figures in a table');

            return null;
        }
        if (! in_array($type, Schema::BLOCK_TYPES, true)) {
            $this->note("{$path}.type", "dropped block with unknown type \"{$type}\"");

            return null;
        }

        return match ($type) {
            'heading' => $this->heading($block, $path),
            'paragraph' => $this->paragraphLike($block, $path),
            'list' => $this->listBlock($block, $path),
            'table' => $this->table($block, $path),
            'code' => $this->code($block, $path),
            'quote' => $this->quote($block, $path),
            'image' => $this->image($block, $path),
            'pageBreak' => $this->pageBreak($block, $path),
            'hr' => array_key_exists('keepNext', $block) ? ['type' => 'hr', 'keepNext' => $block['keepNext']] : ['type' => 'hr'],
        };
    }

    /** @param array<string, mixed> $block */
    private function heading(array $block, string $path): array
    {
        $level = $block['level'] ?? 1;
        if (! is_int($level)) {
            $level = is_numeric($level) ? (int) $level : 1;
            $this->note("{$path}.level", 'coerced heading level to an integer');
        }
        $clamped = max(1, min(Schema::MAX_HEADING_LEVEL, $level));
        if ($clamped !== $level) {
            $this->note("{$path}.level", "clamped heading level {$level} to {$clamped}");
        }
        $block['level'] = $clamped;

        return $this->paragraphLike($block, $path);
    }

    /** @param array<string, mixed> $block */
    private function paragraphLike(array $block, string $path): array
    {
        $block['runs'] = $this->runs($block, $path);
        unset($block['text']);

        return $block;
    }

    /** @param array<string, mixed> $block */
    private function listBlock(array $block, string $path): array
    {
        $items = $block['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items)) {
            $this->note("{$path}.items", 'defaulted missing list items to []');
            $items = [];
        }
        $block['items'] = $this->items($items, "{$path}.items");
        if (isset($block['ordered']) && ! is_bool($block['ordered'])) {
            $block['ordered'] = (bool) $block['ordered'];
            $this->note("{$path}.ordered", 'coerced ordered flag to boolean');
        }

        return $block;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function items(array $items, string $path): array
    {
        $out = [];
        foreach ($items as $i => $item) {
            $itemPath = "{$path}[{$i}]";
            if (is_string($item)) {
                $this->note($itemPath, 'coerced bare string list item to {runs}');
                $out[] = ['runs' => [['text' => $item]]];

                continue;
            }
            if (! is_array($item)) {
                $this->note($itemPath, 'dropped non-object list item');

                continue;
            }
            if (array_key_exists('revision', $item)) {
                [$item, $deleted, $unreadable] = $this->acceptRevision($item, $itemPath, 'list item');
                if ($deleted) {
                    // The item goes; its nested items are their own, and stay.
                    $children = is_array($item['children'] ?? null) && array_is_list($item['children'])
                        ? $this->items($item['children'], "{$itemPath}.children")
                        : [];
                    $n = count($children);
                    $this->note("{$itemPath}.revision", ($unreadable ? self::UNREADABLE.': removed the list item' : 'accepted a deleted list item: removed it')
                        .($n === 0 ? '' : ', and moved its '.($n === 1 ? '1 nested item' : "{$n} nested items").' up into its place'));
                    array_push($out, ...$children);

                    continue;
                }
            }
            $item['runs'] = $this->runs($item, $itemPath);
            unset($item['text']);
            if (isset($item['children'])) {
                if (is_array($item['children']) && array_is_list($item['children'])) {
                    $item['children'] = $this->items($item['children'], "{$itemPath}.children");
                    if ($item['children'] === []) {
                        unset($item['children']);
                    }
                } else {
                    unset($item['children']);
                    $this->note("{$itemPath}.children", 'dropped invalid children');
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @param array<string, mixed> $block */
    private function table(array $block, string $path): array
    {
        $rows = $block['rows'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            $this->note("{$path}.rows", 'defaulted missing table rows to []');
            $rows = [];
        }
        $outRows = [];
        foreach ($rows as $r => $row) {
            $rowPath = "{$path}.rows[{$r}]";
            if (is_array($row) && array_is_list($row) && $row !== []) {
                $this->note($rowPath, 'coerced a bare list of cells to {cells}');
                $row = ['cells' => $row];
            }
            if (! is_array($row)) {
                $this->note($rowPath, 'dropped non-object table row');

                continue;
            }
            if (array_key_exists('revision', $row)) {
                [$row, $deleted, $unreadable] = $this->acceptRevision($row, $rowPath, 'table row');
                if ($deleted) {
                    $this->note("{$rowPath}.revision", ($unreadable ? self::UNREADABLE : 'accepted a tracked deletion').': dropped the table row');

                    continue;
                }
            }
            $cells = $row['cells'] ?? null;
            if (! is_array($cells) || ! array_is_list($cells)) {
                $this->note("{$rowPath}.cells", 'defaulted missing cells to []');
                $cells = [];
            }
            $outCells = [];
            foreach ($cells as $c => $cell) {
                $cellPath = "{$rowPath}.cells[{$c}]";
                if (is_string($cell) || is_int($cell) || is_float($cell)) {
                    $this->note($cellPath, 'coerced bare value cell to {blocks: [paragraph]}');
                    $outCells[] = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => (string) $cell]]]]];

                    continue;
                }
                if (! is_array($cell)) {
                    $this->note($cellPath, 'dropped non-object table cell');

                    continue;
                }
                if (array_key_exists('revision', $cell)) {
                    [$cell, $deleted, $unreadable] = $this->acceptRevision($cell, $cellPath, 'table cell');
                    if ($deleted) {
                        // Emptied, not dropped: a missing cell would shift the columns after it.
                        $this->note("{$cellPath}.revision", ($unreadable ? self::UNREADABLE : 'accepted a tracked deletion').': emptied the table cell');
                        unset($cell['text']);
                        $cell['blocks'] = [];
                    }
                }
                $cellBlocks = $cell['blocks'] ?? null;
                if (! is_array($cellBlocks) || ! array_is_list($cellBlocks)) {
                    if (isset($cell['text']) && is_string($cell['text'])) {
                        $this->note("{$cellPath}.blocks", 'coerced cell "text" shorthand to a paragraph block');
                        $cellBlocks = [['type' => 'paragraph', 'runs' => [['text' => $cell['text']]]]];
                        unset($cell['text']);
                    } else {
                        $this->note("{$cellPath}.blocks", 'defaulted missing cell blocks to []');
                        $cellBlocks = [];
                    }
                }
                $cell['blocks'] = $this->blocks($cellBlocks, "{$cellPath}.blocks");
                $outCells[] = $cell;
            }
            $row['cells'] = $outCells;
            if (isset($row['header']) && ! is_bool($row['header'])) {
                $row['header'] = (bool) $row['header'];
                $this->note("{$rowPath}.header", 'coerced header flag to boolean');
            }
            $outRows[] = $row;
        }
        $block['rows'] = $outRows;

        return $block;
    }

    /** @param array<string, mixed> $block */
    private function code(array $block, string $path): array
    {
        if (! is_string($block['text'] ?? null)) {
            if (is_scalar($block['text'] ?? null)) {
                $block['text'] = (string) $block['text'];
                $this->note("{$path}.text", 'coerced code text to string');
            } else {
                $block['text'] = '';
                $this->note("{$path}.text", 'defaulted missing code text to ""');
            }
        }

        return $block;
    }

    /** @param array<string, mixed> $block */
    private function quote(array $block, string $path): array
    {
        $blocks = $block['blocks'] ?? null;
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            if (isset($block['text']) && is_string($block['text'])) {
                $this->note("{$path}.blocks", 'coerced quote "text" shorthand to a paragraph block');
                $blocks = [['type' => 'paragraph', 'runs' => [['text' => $block['text']]]]];
                unset($block['text']);
            } else {
                $this->note("{$path}.blocks", 'defaulted missing quote blocks to []');
                $blocks = [];
            }
        }
        $block['blocks'] = $this->blocks($blocks, "{$path}.blocks");

        return $block;
    }

    /** @param array<string, mixed> $block */
    private function image(array $block, string $path): ?array
    {
        $src = $block['src'] ?? null;
        try {
            if (! is_string($src)) {
                throw new ImageException('image has no src');
            }
            Image::fromDataUrl($src, $this->maxImagePixels);
        } catch (ImageException $e) {
            $this->note("{$path}.src", 'dropped an image that cannot be embedded: '.$e->getMessage());

            return null;
        }

        return $block;
    }

    /**
     * @param  array<string, mixed>  $owner
     * @return list<array<string, mixed>>
     */
    private function runs(array $owner, string $path): array
    {
        $runs = $owner['runs'] ?? null;
        if (! is_array($runs) || ! array_is_list($runs)) {
            if (isset($owner['text']) && is_string($owner['text'])) {
                $this->note("{$path}.runs", 'coerced "text" string shorthand to runs');

                return [['text' => $owner['text']]];
            }
            if (is_string($runs)) {
                $this->note("{$path}.runs", 'coerced string runs to a single run');

                return [['text' => $runs]];
            }
            $this->note("{$path}.runs", 'defaulted missing runs to []');

            return [];
        }

        $out = [];
        foreach ($runs as $i => $run) {
            $runPath = "{$path}.runs[{$i}]";
            if (is_string($run)) {
                $this->note($runPath, 'coerced bare string run to {text}');
                $out[] = ['text' => $run];

                continue;
            }
            if (! is_array($run)) {
                $this->note($runPath, 'dropped non-object run');

                continue;
            }
            if (array_key_exists('revision', $run)) {
                $kind = Schema::revisionKind($run['revision']);
                if ($run['revision'] === null) {
                    unset($run['revision']);
                    $this->note("{$runPath}.revision", 'removed an empty "revision"');
                } elseif ($kind === null) {
                    // Unreadable: a deletion, footnote and all (last-word-ui's fail-safe).
                    $this->note("{$runPath}.revision", self::UNREADABLE.': dropped the run');

                    continue;
                } elseif (in_array($kind, Schema::REVISION_DELETED, true)) {
                    $this->note("{$runPath}.revision", $kind === 'delete'
                        ? 'accepted a tracked deletion: dropped the deleted run'
                        : 'accepted a tracked move: dropped the moved-from run (its text is kept where it moved to)');

                    continue;
                } else {
                    unset($run['revision']);
                    $this->note("{$runPath}.revision", match ($kind) {
                        'insert' => 'accepted a tracked insertion: kept the run\'s text and removed "revision"',
                        'moveTo' => 'accepted a tracked move: kept the moved-to run\'s text and removed "revision"',
                        default => 'accepted a tracked formatting change: kept the run as formatted and removed "revision"',
                    });
                }
            }
            if (array_key_exists('footnote', $run)) {
                array_push($out, ...$this->footnoteRun($run, $runPath));

                continue;
            }
            if (! is_string($run['text'] ?? null)) {
                if (is_scalar($run['text'] ?? null)) {
                    $run['text'] = (string) $run['text'];
                    $this->note("{$runPath}.text", 'coerced run text to string');
                } else {
                    $this->note($runPath, 'dropped run without text');

                    continue;
                }
            }
            foreach (Schema::RUN_FLAGS as $flag) {
                if (isset($run[$flag]) && ! is_bool($run[$flag])) {
                    $run[$flag] = (bool) $run[$flag];
                    $this->note("{$runPath}.{$flag}", "coerced {$flag} flag to boolean");
                }
            }
            if (isset($run['link']) && ! Schema::linkAllowed($run['link'])) {
                unset($run['link']);
                $this->note("{$runPath}.link", 'removed a link that is not an http://, https:// or mailto: URL; the text is kept');
            }
            if (isset($run['size']) && (is_int($run['size']) || is_float($run['size']))) {
                $run['size'] = $this->clampSize($run['size'], "{$runPath}.size");
            }
            $out[] = $run;
        }

        return $out;
    }

    /**
     * A footnote run, repaired as last-word repairs one: text typed on the mark
     * moves to a run of its own before it (losing nothing), a missing `text`
     * becomes "", a bare string or list of blocks is wrapped, and a footnote
     * where one cannot go (a band, another footnote) is dropped with a note.
     *
     * @param  array<string, mixed>  $run
     * @return list<array<string, mixed>>
     */
    private function footnoteRun(array $run, string $path): array
    {
        $note = $run['footnote'];
        unset($run['footnote']);
        $out = [];
        if (is_scalar($run['text'] ?? null) && (string) $run['text'] !== '') {
            $run['text'] = (string) $run['text'];
            $out[] = $run;
            $this->note("{$path}.text", 'moved text typed on a footnote mark into a run of its own before it');
        }
        if ($this->context !== 'body') {
            $this->note("{$path}.footnote", $this->context === 'band'
                ? 'dropped a footnote: a header or footer cannot hold one'
                : 'dropped a footnote inside a footnote');

            return $out;
        }
        if (is_string($note) && $note !== '') {
            $note = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $note]]]]];
            $this->note("{$path}.footnote", 'coerced a string footnote to {blocks: [paragraph]}');
        } elseif (is_array($note) && $note !== [] && array_is_list($note)) {
            $note = ['blocks' => $note];
            $this->note("{$path}.footnote", 'coerced a list of blocks to {blocks}');
        }
        $blocks = is_array($note) ? ($note['blocks'] ?? null) : null;
        if (is_string($blocks) && $blocks !== '') {
            $blocks = [['type' => 'paragraph', 'runs' => [['text' => $blocks]]]];
        }
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            $this->note("{$path}.footnote", 'dropped a footnote without blocks');

            return $out;
        }
        $this->context = 'footnote';
        $blocks = $this->blocks($blocks, "{$path}.footnote.blocks");
        $this->context = 'body';
        if ($blocks === []) {
            $this->note("{$path}.footnote", 'dropped a footnote with no blocks left');

            return $out;
        }
        if (! array_key_exists('text', $run)) {
            $this->note("{$path}.text", 'defaulted a footnote run\'s text to ""');
        }
        $out[] = ['text' => '', 'footnote' => ['blocks' => $blocks]];

        return $out;
    }

    private function clampSize(int|float $size, string $path): int|float
    {
        if ($size < Schema::MIN_TEXT_SIZE) {
            $this->note($path, 'raised a text size below '.Schema::MIN_TEXT_SIZE.'pt to '.Schema::MIN_TEXT_SIZE.'pt; smaller text reads as hidden');

            return Schema::MIN_TEXT_SIZE;
        }
        if ($size > Schema::MAX_TEXT_SIZE) {
            $this->note($path, 'lowered a text size above '.Schema::MAX_TEXT_SIZE.'pt to '.Schema::MAX_TEXT_SIZE.'pt');

            return Schema::MAX_TEXT_SIZE;
        }

        return $size;
    }

    /**
     * Remove the property an error path names, when it is optional.
     *
     * @param  array<string, mixed>  $doc
     */
    private function dropPath(array &$doc, string $path): bool
    {
        if (preg_match_all('/([A-Za-z]+)|\[(\d+)\]/', $path, $m, PREG_SET_ORDER) === 0) {
            return false;
        }
        $keys = [];
        foreach ($m as $part) {
            $keys[] = ($part[1] ?? '') !== '' ? $part[1] : (int) $part[2];
        }
        $last = array_pop($keys);
        if (! is_string($last) || ! in_array($last, self::OPTIONAL, true)) {
            return false;
        }
        $node = &$doc;
        foreach ($keys as $k) {
            if (! is_array($node) || ! array_key_exists($k, $node)) {
                return false;
            }
            $node = &$node[$k];
        }
        if (! is_array($node) || ! array_key_exists($last, $node)) {
            return false;
        }
        unset($node[$last]);

        return true;
    }

    private function note(string $path, string $message): void
    {
        $this->notes[] = ['path' => $path, 'message' => $message];
    }
}

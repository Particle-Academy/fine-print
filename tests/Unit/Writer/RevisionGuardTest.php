<?php

declare(strict_types=1);

use FinePrint\Agent;
use FinePrint\Exceptions\SchemaException;

/*
 * Tracked changes are a fail-safe, not a feature. last-word's model can carry
 * `revision` on runs, paragraph and heading blocks and list items. The writer
 * draws only text, so a pending deletion printed as live text: deleted words in
 * the PDF, a silent correctness and data leak. validate() refuses the key
 * (code revision_unsupported) and validateAndRepair() accepts every change, as
 * Word's "Accept All" does. Revisions are never DRAWN (no strike-through view).
 */

/** @param array<string, mixed> $extra */
function fprRev(string $kind, array $extra = []): array
{
    return ['type' => $kind, 'author' => 'A. Reviewer', 'date' => '2026-11-20T10:00:00Z'] + $extra;
}

function fprRun(string $text, ?string $kind = null): array
{
    return $kind === null ? ['text' => $text] : ['text' => $text, 'revision' => fprRev($kind)];
}

/** The paragraph every repair test uses: each kind of run change, in one line. */
function fprMixed(): array
{
    return ['type' => 'paragraph', 'runs' => [
        fprRun('Liveword '),
        fprRun('Deletedword ', 'delete'),
        fprRun('Insertedword ', 'insert'),
        fprRun('Movedfromword ', 'moveFrom'),
        fprRun('Movedtoword ', 'moveTo'),
        fprRun('Formattedword', 'format'),
    ]];
}

/** @return list<array{path: string, message: string, code?: string}> the revision errors only */
function fprRevisionErrors(array $doc): array
{
    return array_values(array_filter(Agent::validate($doc), fn (array $e) => ($e['code'] ?? null) === 'revision_unsupported'));
}

/** Every path at which a `revision` key is still present, anywhere in the value. */
function fprRevisionKeys(mixed $node, string $at = ''): array
{
    if (! is_array($node)) {
        return [];
    }
    $found = array_key_exists('revision', $node) ? [$at === '' ? 'revision' : "{$at}.revision"] : [];
    foreach ($node as $k => $v) {
        array_push($found, ...fprRevisionKeys($v, $at === '' ? (string) $k : "{$at}.{$k}"));
    }

    return $found;
}

/** Repair, assert it is clean and revision-free, write it, and return the PDF's text. */
function fprRepairedText(array $doc): array
{
    $r = Agent::validateAndRepair($doc);
    expect($r['ok'])->toBeTrue()
        ->and(fprRevisionKeys($r['schema']))->toBe([])
        ->and(Agent::validate($r['schema']))->toBe([]);

    return ['result' => $r, 'text' => fpwAllText(fpwRead(fpwWrite($r['schema'])))];
}

// ---------------------------------------------------------------------------
// validate(): refused everywhere the model can hold text

dataset('revision placements', [
    'a run' => [
        ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('a'), fprRun('b', 'delete')]]]],
        'blocks[0].runs[1].revision',
    ],
    'a heading run' => [
        ['blocks' => [['type' => 'heading', 'level' => 2, 'runs' => [fprRun('b', 'moveFrom')]]]],
        'blocks[0].runs[0].revision',
    ],
    'a paragraph block' => [
        ['blocks' => [['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('b')]]]],
        'blocks[0].revision',
    ],
    'a heading block' => [
        ['blocks' => [['type' => 'heading', 'level' => 1, 'revision' => fprRev('format'), 'runs' => [fprRun('b')]]]],
        'blocks[0].revision',
    ],
    'a list item' => [
        ['blocks' => [['type' => 'list', 'items' => [['runs' => [fprRun('b')], 'revision' => fprRev('delete')]]]]],
        'blocks[0].items[0].revision',
    ],
    'a nested list item run' => [
        ['blocks' => [['type' => 'list', 'items' => [['runs' => [fprRun('a')], 'children' => [['runs' => [fprRun('b', 'delete')]]]]]]]],
        'blocks[0].items[0].children[0].runs[0].revision',
    ],
    'a table cell paragraph run' => [
        ['blocks' => [['type' => 'table', 'rows' => [['cells' => [['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('b', 'delete')]]]]]]]]]],
        'blocks[0].rows[0].cells[0].blocks[0].runs[0].revision',
    ],
    'a table cell block' => [
        ['blocks' => [['type' => 'table', 'rows' => [['cells' => [['blocks' => [['type' => 'paragraph', 'revision' => fprRev('insert'), 'runs' => [fprRun('b')]]]]]]]]]],
        'blocks[0].rows[0].cells[0].blocks[0].revision',
    ],
    'a quote paragraph run' => [
        ['blocks' => [['type' => 'quote', 'blocks' => [['type' => 'paragraph', 'runs' => [fprRun('b', 'delete')]]]]]],
        'blocks[0].blocks[0].runs[0].revision',
    ],
    'a footnote paragraph run' => [
        ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('a'), ['text' => '', 'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('b', 'delete')]]]]]]]]],
        'blocks[0].runs[1].footnote.blocks[0].runs[0].revision',
    ],
    'a header band run' => [
        ['page' => ['header' => ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('b', 'delete')]]]]], 'blocks' => [fpwPara('x')]],
        'page.header.blocks[0].runs[0].revision',
    ],
    'a footer band block' => [
        ['page' => ['footer' => ['blocks' => [['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('b')]]]]], 'blocks' => [fpwPara('x')]],
        'page.footer.blocks[0].revision',
    ],
    'a break\'s first-page header' => [
        ['blocks' => [fpwPara('x'), ['type' => 'pageBreak', 'page' => ['firstHeader' => ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('b', 'insert')]]]]]], fpwPara('y')]],
        'blocks[1].page.firstHeader.blocks[0].runs[0].revision',
    ],
    'a table row' => [
        ['blocks' => [['type' => 'table', 'rows' => [['revision' => fprRev('delete'), 'cells' => [['blocks' => [fpwPara('b')]]]]]]]],
        'blocks[0].rows[0].revision',
    ],
    'a table cell' => [
        ['blocks' => [['type' => 'table', 'rows' => [['cells' => [['revision' => fprRev('delete'), 'blocks' => [fpwPara('b')]]]]]]]],
        'blocks[0].rows[0].cells[0].revision',
    ],
    'a block of another type' => [
        ['blocks' => [['type' => 'code', 'text' => 'b', 'revision' => fprRev('delete')]]],
        'blocks[0].revision',
    ],
]);

it('refuses a revision key with a stable code, its path and how to fix it', function (array $doc, string $path) {
    $errors = fprRevisionErrors($doc);

    expect($errors)->toHaveCount(1)
        ->and($errors[0]['path'])->toBe($path)
        ->and($errors[0]['code'])->toBe('revision_unsupported')
        ->and($errors[0]['message'])->toContain('tracked change')->toContain('accept')->toContain('validateAndRepair');
})->with('revision placements');

it('refuses to write a document with a revision, so deleted text cannot be printed', function (array $doc) {
    expect(fn () => fpwWrite($doc))->toThrow(SchemaException::class);
})->with('revision placements');

it('refuses every shape of revision, including an empty or unrecognised one', function (mixed $revision) {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'b', 'revision' => $revision]]]]];

    expect(fprRevisionErrors($doc))->toHaveCount(1);
})->with([
    'object with type' => [fprRev('delete')],
    'object with kind' => [['kind' => 'insert']],
    'bare string' => ['moveTo'],
    'named key' => [['moveFrom' => ['author' => 'x']]],
    'null' => [null],
    'unknown kind' => [['type' => 'reject']],
    'list' => [[1, 2]],
]);

it('names the change in the message without quoting the document\'s text', function () {
    $errors = fprRevisionErrors(['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Confidentialword', 'delete')]]]]);

    expect($errors[0]['message'])->toContain('"delete"')->not->toContain('Confidentialword');
});

it('still validates a document with no revision as before', function () {
    expect(Agent::validate(['blocks' => [fpwPara('plain'), ['type' => 'paragraph', 'runs' => [['text' => 'x', 'revisionNote' => 'decoration']]]]]))->toBe([]);
});

// ---------------------------------------------------------------------------
// validateAndRepair(): accept all

it('accepts every run change in a mixed paragraph, and the deleted text never reaches the PDF', function () {
    ['result' => $r, 'text' => $text] = fprRepairedText(['blocks' => [fprMixed()]]);

    expect($r['schema']['blocks'])->toBe([['type' => 'paragraph', 'runs' => [
        ['text' => 'Liveword '],
        ['text' => 'Insertedword '],
        ['text' => 'Movedtoword '],
        ['text' => 'Formattedword'],
    ]]])
        ->and($text)->toContain('Liveword')->toContain('Insertedword')->toContain('Movedtoword')->toContain('Formattedword')
        ->and($text)->not->toContain('Deletedword')->not->toContain('Movedfromword');

    $notes = array_column($r['errors'], 'message', 'path');
    expect($notes)->toBe([
        'blocks[0].runs[1].revision' => 'accepted a tracked deletion: dropped the deleted run',
        'blocks[0].runs[2].revision' => 'accepted a tracked insertion: kept the run\'s text and removed "revision"',
        'blocks[0].runs[3].revision' => 'accepted a tracked move: dropped the moved-from run (its text is kept where it moved to)',
        'blocks[0].runs[4].revision' => 'accepted a tracked move: kept the moved-to run\'s text and removed "revision"',
        'blocks[0].runs[5].revision' => 'accepted a tracked formatting change: kept the run as formatted and removed "revision"',
    ]);
});

it('renders an inserted run', function () {
    ['text' => $text] = fprRepairedText(['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Onlyinserted', 'insert')]]]]);

    expect($text)->toContain('Onlyinserted');
});

it('keeps the run\'s other properties when it accepts a change', function () {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'paragraph', 'runs' => [
        ['text' => 'Boldnow', 'bold' => true, 'revision' => fprRev('format', ['from' => ['bold' => false]])],
    ]]]]);

    expect($r['schema']['blocks'][0]['runs'])->toBe([['text' => 'Boldnow', 'bold' => true]]);
});

it('accepts the changes inside table cells', function () {
    $doc = ['blocks' => [['type' => 'table', 'rows' => [
        ['cells' => [['blocks' => [fprMixed()]], ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Celldeleted', 'delete'), fprRun('Cellkept')]]]]]],
    ]]]];
    ['text' => $text] = fprRepairedText($doc);

    expect($text)->toContain('Liveword')->toContain('Insertedword')->toContain('Cellkept')
        ->and($text)->not->toContain('Deletedword')->not->toContain('Movedfromword')->not->toContain('Celldeleted');
});

it('accepts the changes inside list items, nested ones included', function () {
    $doc = ['blocks' => [['type' => 'list', 'items' => [
        ['runs' => [fprRun('Itemlive '), fprRun('Itemdeleted', 'delete')], 'children' => [
            ['runs' => [fprRun('Childdeleted ', 'moveFrom'), fprRun('Childinserted', 'insert')]],
        ]],
        ['runs' => [fprRun('Wholeitemgone')], 'revision' => fprRev('delete')],
        ['runs' => [fprRun('Newitem')], 'revision' => fprRev('insert')],
    ]]]];
    ['result' => $r, 'text' => $text] = fprRepairedText($doc);

    expect($text)->toContain('Itemlive')->toContain('Childinserted')->toContain('Newitem')
        ->and($text)->not->toContain('Itemdeleted')->not->toContain('Childdeleted')->not->toContain('Wholeitemgone')
        ->and($r['schema']['blocks'][0]['items'])->toHaveCount(2);
    $notes = array_column($r['errors'], 'message', 'path');
    expect($notes['blocks[0].items[1].revision'])->toBe('accepted a deleted list item: removed it')
        ->and($notes['blocks[0].items[2].revision'])->toBe('accepted a tracked insertion of the list item: removed "revision"');
});

it('lifts the nested items of a deleted list item into its place', function () {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'list', 'items' => [
        ['runs' => [fprRun('Gone')], 'revision' => fprRev('delete'), 'children' => [['runs' => [fprRun('Staysone')]], ['runs' => [fprRun('Staystwo')]]]],
        ['runs' => [fprRun('After')]],
    ]]]]);

    expect($r['ok'])->toBeTrue()
        ->and(array_map(fn ($i) => $i['runs'][0]['text'], $r['schema']['blocks'][0]['items']))->toBe(['Staysone', 'Staystwo', 'After'])
        ->and(array_column($r['errors'], 'message', 'path')['blocks[0].items[0].revision'])
        ->toBe('accepted a deleted list item: removed it, and moved its 2 nested items up into its place');
});

it('accepts the changes in header and footer bands', function () {
    $doc = ['page' => [
        'header' => ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Headlive '), fprRun('Headdeleted', 'delete'), fprRun('Headinserted', 'insert')]]]],
        'footer' => ['blocks' => [
            ['type' => 'paragraph', 'runs' => [fprRun('Footdeleted', 'moveFrom'), fprRun('Footlive')]],
            ['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('Footblockgone', 'delete')]],
        ]],
    ], 'blocks' => [fpwPara('Body')]];
    ['text' => $text] = fprRepairedText($doc);

    expect($text)->toContain('Headlive')->toContain('Headinserted')->toContain('Footlive')->toContain('Body')
        ->and($text)->not->toContain('Headdeleted')->not->toContain('Footdeleted')->not->toContain('Footblockgone');
});

it('accepts the changes in a footnote', function () {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [
        fprRun('Noted'),
        ['text' => '', 'footnote' => ['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Notedeleted ', 'delete'), fprRun('Notekept')]]]]],
    ]]]];
    ['text' => $text] = fprRepairedText($doc);

    expect($text)->toContain('Notekept')->not->toContain('Notedeleted');
});

it('drops a deleted run that carries a footnote, footnote and all', function () {
    $doc = ['blocks' => [['type' => 'paragraph', 'runs' => [
        fprRun('Body'),
        ['text' => '', 'revision' => fprRev('delete'), 'footnote' => ['blocks' => [fpwPara('Deletednote')]]],
    ]]]];
    ['text' => $text] = fprRepairedText($doc);

    expect($text)->toContain('Body')->not->toContain('Deletednote');
});

// Block marks: a deleted paragraph mark joins the paragraph to the next one,
// as Word does; the merged paragraph keeps the NEXT one's properties, since its
// mark is the one that survives.

it('merges a paragraph whose mark is deleted into the following paragraph', function () {
    $r = Agent::validateAndRepair(['blocks' => [
        ['type' => 'paragraph', 'align' => 'right', 'revision' => fprRev('delete'), 'runs' => [fprRun('Joined ')]],
        ['type' => 'paragraph', 'align' => 'center', 'runs' => [fprRun('Tail')]],
    ]]);

    expect($r['ok'])->toBeTrue()
        ->and($r['schema']['blocks'])->toBe([['type' => 'paragraph', 'align' => 'center', 'runs' => [['text' => 'Joined '], ['text' => 'Tail']]]])
        ->and(array_column($r['errors'], 'message', 'path'))->toBe([
            'blocks[0].revision' => 'accepted a deleted paragraph mark: joined what is left of the paragraph (1 run) to the start of the next one',
        ]);
    expect(fpwAllText(fpwRead(fpwWrite($r['schema']))))->toContain('Joined Tail');
});

it('merges a deleted heading mark into the following paragraph, and chains of them', function () {
    $r = Agent::validateAndRepair(['blocks' => [
        ['type' => 'heading', 'level' => 2, 'revision' => fprRev('delete'), 'runs' => [fprRun('One ')]],
        ['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('Two ')]],
        ['type' => 'heading', 'level' => 3, 'runs' => [fprRun('Three')]],
    ]]);

    expect($r['ok'])->toBeTrue()
        ->and($r['schema']['blocks'])->toBe([['type' => 'heading', 'level' => 3, 'runs' => [['text' => 'One '], ['text' => 'Two '], ['text' => 'Three']]]]);
});

it('a wholly deleted paragraph leaves nothing behind when it merges', function () {
    ['result' => $r, 'text' => $text] = fprRepairedText(['blocks' => [
        ['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('Wholegone', 'delete')]],
        fpwPara('Next'),
    ]]);

    expect($r['schema']['blocks'])->toBe([fpwPara('Next')])
        ->and($text)->toContain('Next')->not->toContain('Wholegone');
});

it('removes and reports a deleted-mark paragraph with no paragraph after it to merge into', function (array $after) {
    $r = Agent::validateAndRepair(['blocks' => [
        ['type' => 'paragraph', 'revision' => fprRev('delete'), 'runs' => [fprRun('Stranded'), fprRun('Two')]],
        ...$after,
    ]]);

    expect($r['ok'])->toBeTrue()
        ->and(fprRevisionKeys($r['schema']))->toBe([])
        ->and(json_encode($r['schema']))->not->toContain('Stranded')
        ->and(array_column($r['errors'], 'message', 'path')['blocks[0].revision'])
        ->toBe('accepted a deleted paragraph mark: removed the paragraph and its 2 runs, as no paragraph or heading follows it to merge into');
})->with([
    'at the end' => [[]],
    'before a table' => [[['type' => 'table', 'rows' => [['cells' => [['blocks' => [fpwPara('cell')]]]]]]]],
    'before a list' => [[['type' => 'list', 'items' => [['runs' => [fprRun('item')]]]]]],
]);

it('accepts an inserted or reformatted paragraph by removing the key', function (string $kind, string $message) {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'paragraph', 'revision' => fprRev($kind), 'runs' => [fprRun('Kept')]]]]);

    expect($r['ok'])->toBeTrue()
        ->and($r['schema']['blocks'])->toBe([fpwPara('Kept')])
        ->and(array_column($r['errors'], 'message', 'path'))->toBe(['blocks[0].revision' => $message]);
})->with([
    ['insert', 'accepted a tracked insertion of the paragraph: removed "revision"'],
    ['format', 'accepted a tracked formatting change of the paragraph: removed "revision"'],
]);

it('drops a deleted block of another type, a deleted table row, and empties a deleted cell', function () {
    ['result' => $r, 'text' => $text] = fprRepairedText(['blocks' => [
        ['type' => 'code', 'text' => 'Codegone', 'revision' => fprRev('delete')],
        ['type' => 'table', 'rows' => [
            ['revision' => fprRev('delete'), 'cells' => [['blocks' => [fpwPara('Rowgone')]]]],
            ['cells' => [['revision' => fprRev('delete'), 'blocks' => [fpwPara('Cellgone')]], ['blocks' => [fpwPara('Cellstays')]]]],
        ]],
    ]]);

    expect($text)->toContain('Cellstays')->not->toContain('Codegone')->not->toContain('Rowgone')->not->toContain('Cellgone');
    $notes = array_column($r['errors'], 'message', 'path');
    expect($notes['blocks[0].revision'])->toBe('accepted a tracked deletion: dropped the code block')
        ->and($notes['blocks[1].rows[0].revision'])->toBe('accepted a tracked deletion: dropped the table row')
        ->and($notes['blocks[1].rows[1].cells[0].revision'])->toBe('accepted a tracked deletion: emptied the table cell');
});

it('reads the change from type, kind or a bare string', function (mixed $revision) {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Keep'), ['text' => 'Gone', 'revision' => $revision]]]]]);

    expect($r['ok'])->toBeTrue()->and($r['schema']['blocks'][0]['runs'])->toBe([['text' => 'Keep']]);
})->with([
    'type' => [['type' => 'delete']],
    'kind' => [['kind' => 'delete', 'author' => 'x']],
    'string' => ['delete'],
    'a single named key' => [['delete' => ['author' => 'x', 'date' => '2026-11-20']]],
    'type and kind agreeing' => [['type' => 'delete', 'kind' => 'delete']],
]);

it('reads an insertion given as a single named key, and keeps its text', function () {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Namedinsert', 'revision' => ['insert' => ['author' => 'x']]]]]]]);

    expect($r['ok'])->toBeTrue()->and($r['schema']['blocks'][0]['runs'])->toBe([['text' => 'Namedinsert']]);
});

it('removes an empty revision', function () {
    $r = Agent::validateAndRepair(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Keep', 'revision' => null]]]]]);

    expect($r['ok'])->toBeTrue()
        ->and($r['schema']['blocks'][0]['runs'])->toBe([['text' => 'Keep']])
        ->and(array_column($r['errors'], 'message', 'path'))->toBe(['blocks[0].runs[0].revision' => 'removed an empty "revision"']);
});

// A change it cannot read is treated as a deletion, as last-word-ui's
// fail-safe does: dropping text it should have kept is recoverable from the
// source; printing text that was deleted is not.

dataset('unreadable revisions', [
    'unknown kind' => [['type' => 'reject']],
    'conflicting kinds' => [['type' => 'insert', 'kind' => 'delete']],
    'two named keys' => [['insert' => true, 'delete' => true]],
    'no kind' => [['author' => 'x']],
    'empty object' => [[]],
    'a list' => [['delete']],
    'a number' => [7],
]);

it('treats a run change it cannot read as a deletion, and says so', function (mixed $revision) {
    ['result' => $r, 'text' => $text] = fprRepairedText(['blocks' => [['type' => 'paragraph', 'runs' => [fprRun('Keep'), ['text' => 'Maybegone', 'revision' => $revision]]]]]);

    expect($r['schema']['blocks'][0]['runs'])->toBe([['text' => 'Keep']])
        ->and($text)->toContain('Keep')->not->toContain('Maybegone')
        ->and(array_column($r['errors'], 'message', 'path'))->toBe([
            'blocks[0].runs[1].revision' => 'could not read the tracked change, so treated it as a deletion (fail-safe): dropped the run',
        ]);
})->with('unreadable revisions');

it('treats a block change it cannot read as a deletion', function (mixed $revision) {
    ['result' => $r, 'text' => $text] = fprRepairedText(['blocks' => [
        ['type' => 'code', 'text' => 'Codemaybe', 'revision' => $revision],
        ['type' => 'list', 'items' => [['runs' => [fprRun('Itemmaybe')], 'revision' => $revision], ['runs' => [fprRun('Itemstays')]]]],
        ['type' => 'paragraph', 'revision' => $revision, 'runs' => [fprRun('Markmaybe ')]],
        fpwPara('Last'),
    ]]);

    expect($text)->toContain('Itemstays')->toContain('Markmaybe Last')
        ->not->toContain('Codemaybe')->not->toContain('Itemmaybe');
    expect(array_column($r['errors'], 'message', 'path')['blocks[0].revision'])
        ->toBe('could not read the tracked change, so treated it as a deletion (fail-safe): dropped the code block');
})->with('unreadable revisions');

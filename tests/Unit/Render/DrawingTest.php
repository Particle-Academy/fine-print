<?php

declare(strict_types=1);

use FinePrint\Exceptions\RefusedException;
use FinePrint\Render\Drawing;
use FinePrint\Render\Path;

function drawingRect(float $x, float $y, float $w, float $h): Path
{
    $p = new Path;
    $p->rect($x, $y, $w, $h);

    return $p;
}

/** Device pixels that are not the background, as [minX, minY, maxX, maxY], or null. */
function drawingInk(Drawing $d, array $background = [255, 255, 255]): ?array
{
    $box = null;
    for ($y = 0; $y < $d->pixelHeight; $y++) {
        for ($x = 0; $x < $d->pixelWidth; $x++) {
            if ($d->pixel($x, $y) !== $background) {
                $box = $box === null ? [$x, $y, $x, $y] : [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y)];
            }
        }
    }

    return $box;
}

it('fills in screen coordinates: origin top left, y down, scaled to device pixels', function (): void {
    $d = new Drawing(20, 10, scale: 2.0);
    $d->fill(drawingRect(3, 1, 4, 2), '#1d4ed8');

    expect([$d->pixelWidth, $d->pixelHeight])->toBe([40, 20])
        ->and(drawingInk($d))->toBe([6, 2, 13, 5])
        ->and($d->pixel(6, 2))->toBe([0x1D, 0x4E, 0xD8])
        ->and($d->pixel(5, 2))->toBe([255, 255, 255]);
});

it('starts on the background it is given and blends opacity over it', function (): void {
    $d = new Drawing(4, 4, background: '#0b1220');
    $d->fill(drawingRect(0, 0, 2, 4), '#ffffff', opacity: 0.5);

    expect($d->pixel(3, 3))->toBe([0x0B, 0x12, 0x20])
        ->and($d->pixel(0, 0))->toBe([133, 137, 144]);
});

it('strokes lines, dashed when asked', function (): void {
    $line = new Path;
    $line->moveTo(0, 5);
    $line->lineTo(20, 5);
    $solid = new Drawing(20, 10);
    $solid->stroke($line, '#000000', width: 2.0);
    $dashed = new Drawing(20, 10);
    $dashed->stroke($line, '#000000', width: 2.0, dash: [4, 4]);

    expect(drawingInk($solid))->toBe([0, 4, 19, 5])
        ->and($dashed->pixel(1, 4))->toBe([0, 0, 0])
        ->and($dashed->pixel(5, 4))->toBe([255, 255, 255]);
});

it('draws text upright on its baseline, aligned by its measured width', function (): void {
    $width = Drawing::textWidth('HIE', 20);
    expect($width)->toBeGreaterThan(20.0)->toBeLessThan(40.0)
        ->and(Drawing::textWidth('HIE', 40))->toEqualWithDelta($width * 2, 1e-9)
        ->and(Drawing::textWidth('flat', 20, bold: true))->toBeGreaterThan(Drawing::textWidth('flat', 20));

    $boxes = [];
    foreach (['start', 'middle', 'end'] as $align) {
        $d = new Drawing(120, 40);
        $d->text('HIE', 60, 30, 20, '#000000', $align);
        $boxes[$align] = drawingInk($d);
    }
    // Nothing below the baseline, and the cap height (about 0.72 em) above it.
    expect($boxes['start'][3])->toBe(29)
        ->and($boxes['start'][1])->toBeGreaterThanOrEqual(14)->toBeLessThanOrEqual(16)
        ->and($boxes['start'][0])->toBeGreaterThanOrEqual(60)
        ->and($boxes['end'][2])->toBeLessThanOrEqual(60)
        ->and(($boxes['middle'][0] + $boxes['middle'][2]) / 2)->toBeGreaterThan(57.0)->toBeLessThan(63.0);
});

it('draws an L the right way round, and turns it clockwise', function (): void {
    $d = new Drawing(40, 40);
    $d->text('L', 10, 30, 30, '#000000');
    [$x0, $y0, $x1, $y1] = drawingInk($d);
    // The upright is on the left and the foot at the bottom.
    expect($d->pixel($x0 + 1, $y0 + 1))->toBe([0, 0, 0])
        ->and($d->pixel($x1 - 1, $y0 + 1))->toBe([255, 255, 255])
        ->and($d->pixel($x1 - 1, $y1 - 1))->toBe([0, 0, 0]);

    $turned = new Drawing(40, 40);
    $turned->text('L', 10, 10, 30, '#000000', rotate: 90);
    [$a0, $b0, $a1, $b1] = drawingInk($turned);
    // A quarter turn clockwise: it reads downwards, the upright runs along the top, the foot along the left.
    expect($a1 - $a0)->toBeGreaterThan($b1 - $b0)
        ->and($turned->pixel($a1 - 1, $b0 + 1))->toBe([0, 0, 0])
        ->and($turned->pixel($a0 + 1, $b1 - 1))->toBe([0, 0, 0])
        ->and($turned->pixel($a1 - 1, $b1 - 1))->toBe([255, 255, 255]);
});

it('names what it cannot draw, and refuses it instead of drawing boxes', function (string $text, array $missing): void {
    expect(Drawing::undrawable($text))->toBe($missing);
    $d = new Drawing(50, 20);
    expect(fn () => $d->text($text, 0, 15, 12, '#000000'))
        ->toThrow(fn (RefusedException $e) => expect($e->reason)->toBe('text_glyph'))
        ->and(drawingInk($d))->toBeNull();
})->with([
    'Chinese' => ["Q1 \u{4E2D}\u{6587}", ["\u{4E2D}", "\u{6587}"]],
    'Arabic' => ["\u{0639}", ["\u{0639}"]],
    'Hebrew, which the font has but not in the right order' => ["\u{05D0}\u{05D1}", ["\u{05D0}", "\u{05D1}"]],
    'Myanmar' => ["\u{1000}", ["\u{1000}"]],
    'emoji' => ["\u{1F600} ok", ["\u{1F600}"]],
    'a combining accent' => ["e\u{0301}", ["\u{0301}"]],
    'a right-to-left override' => ["a\u{202E}b", ["\u{202E}"]],
    'bytes that are not UTF-8' => ["a\xFFb", ["\u{FFFD}"]],
    'the rupee sign, which this font lacks' => ["\u{20B9}5", ["\u{20B9}"]],
    'a digit is a string, not an array index' => ["1\u{4E2D}", ["\u{4E2D}"]],
]);

it('draws Latin, Greek, Cyrillic, currency signs and dashes', function (): void {
    expect(Drawing::undrawable("Ünïcödé Łódź Ωμέγα Привет €£¥ – — … · \u{00A0}\u{2212}5\u{200B}\t\n"))->toBe([])
        ->and(Drawing::textWidth("a\u{200B}\u{00AD}b", 10))->toBe(Drawing::textWidth('ab', 10))
        ->and(Drawing::textWidth("a\nb", 10))->toBe(Drawing::textWidth('a b', 10));
});

it('judges the size before it takes any memory', function (): void {
    $before = memory_get_usage();
    expect(fn () => new Drawing(1e6, 1e6, 3.0))->toThrow(fn (RefusedException $e) => expect($e->reason)->toBe('too_many_pixels'))
        ->and(fn () => new Drawing(101, 100, limits: ['maxRenderPixels' => 10_000]))->toThrow(RefusedException::class)
        ->and(memory_get_usage() - $before)->toBeLessThan(200_000)
        ->and((new Drawing(100, 100, limits: ['maxRenderPixels' => 10_000]))->pixelWidth)->toBe(100);
});

it('stops at the time limit it is given', function (): void {
    $d = new Drawing(200, 200, limits: ['renderTimeSeconds' => 0.001]);
    usleep(2000);
    expect(fn () => $d->fill(drawingRect(0, 0, 10, 10), '#000000'))->toThrow(fn (RefusedException $e) => expect($e->reason)->toBe('time_budget'));
});

it('refuses sizes and colours that are not what it reads', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no width' => [fn () => new Drawing(0, 10)],
    'infinite scale' => [fn () => new Drawing(10, 10, INF)],
    'a named background' => [fn () => new Drawing(10, 10, background: 'white')],
    'a short colour' => [fn () => (new Drawing(10, 10))->fill(drawingRect(0, 0, 1, 1), '#fff')],
    'an unknown align' => [fn () => (new Drawing(10, 10))->text('a', 0, 5, 5, '#000000', 'left')],
]);

it('writes a PNG that decodes to the pixels it holds', function (): void {
    $d = new Drawing(3, 2);
    $d->fill(drawingRect(1, 0, 1, 1), '#c2410c');
    $png = $d->png();
    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n");
    $length = unpack('N', $png, 33)[1];
    $raw = gzuncompress(substr($png, 41, $length));
    expect($raw)->toBe("\0\xFF\xFF\xFF\xC2\x41\x0C\xFF\xFF\xFF"."\0".str_repeat("\xFF", 9));
});

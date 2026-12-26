<?php declare(strict_types=1);

namespace TaxmodLabel\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodLabel\Core\LabelCopy;

/** Matrix 1.0 no. 10: a bulk «Copy» saves what the editor saves for a copy opened from the row and saved unchanged. */
final class LabelCopyTest extends TestCase
{
    public function testTheCopyKeepsCategoryLayoutSizeAndRollsUnderTheNewName(): void
    {
        $label = ['id' => 7, 'name' => 'Lot', 'node' => 40, 'key' => '62x29', 'width' => 62, 'height' => 29, 'roll' => 62, 'copies' => 2,
            'layout' => '{"elements":[]}', 'rolls' => ['3', 5], 'complete' => true, 'printers' => ['Brother']];

        self::assertSame(['category' => 40, 'name' => 'Lot (copy)', 'key' => '62x29', 'layout' => '{"elements":[]}', 'rolls' => [3, 5],
            'width' => 62, 'height' => 29, 'roll' => 62, 'copies' => 2], LabelCopy::input($label, 'Lot (copy)'));
    }

    public function testAnEmptyKeyIsFilledFromTheSizeAsTheEditorDoes(): void
    {
        self::assertSame('62x29', LabelCopy::input(['key' => '', 'width' => 62, 'height' => 29], 'X')['key']);
    }

    public function testALabelWithoutSizeSendsNoSizeInsteadOfZero(): void
    {
        $input = LabelCopy::input(['name' => 'Draft', 'node' => 1, 'key' => '', 'width' => 0, 'height' => 0, 'roll' => 0, 'copies' => 1, 'layout' => '', 'rolls' => []], 'Draft (copy)');

        self::assertSame(['category' => 1, 'name' => 'Draft (copy)', 'key' => '', 'layout' => '', 'rolls' => [], 'copies' => 1], $input);
    }
}

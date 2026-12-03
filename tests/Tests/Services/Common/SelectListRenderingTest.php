<?php

/**
 * Regression tests for select-list HTML rendering.
 *
 * @package   OpenEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../library/options.inc.php';

final class SelectListRenderingTest extends TestCase
{
    #[Test]
    public function generateSelectListEscapesJavaScriptInOnchangeAttribute(): void
    {
        $html = generate_select_list(
            tag_name: 'payment_ins0',
            list_id: 'payment_ins',
            currvalue: '',
            title: 'Insurance/Patient',
            empty_name: '',
            class: 'w-100',
            onchange: 'ActionOnInsPat("0")',
        );

        $this->assertStringContainsString('onchange="ActionOnInsPat(&quot;0&quot;)"', $html);
        $this->assertStringNotContainsString('onchange="ActionOnInsPat("0")"', $html);
    }
}

<?php

/**
 * Tests payment distribution account-code selection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/library/payment.inc.php';

class PaymentDistributionTest extends TestCase
{
    public function testSelectsAccountCodeForPaymentAndAdjustment(): void
    {
        $cases = [
            ['insurance', '1', false, 'IPP'],
            ['insurance', '2', false, 'ISP'],
            ['insurance', '3', false, 'ITP'],
            ['insurance', '1', true, 'IA'],
            ['patient', '0', false, 'PP'],
            ['patient', '0', true, 'PA'],
        ];

        foreach ($cases as [$paymentType, $payerType, $isAdjustment, $expected]) {
            $this->assertSame(
                $expected,
                \paymentDistributionAccountCode($paymentType, $payerType, $isAdjustment)
            );
        }
    }

    public function testRejectsMissingPayingEntity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        \paymentDistributionAccountCode('', '1');
    }

    public function testRejectsInvalidInsuranceLevel(): void
    {
        $this->expectException(InvalidArgumentException::class);

        \paymentDistributionAccountCode('insurance', '0');
    }

    public function testRejectsPatientDistributionAtInsuranceLevel(): void
    {
        $this->expectException(InvalidArgumentException::class);

        \paymentDistributionAccountCode('patient', '1');
    }
}

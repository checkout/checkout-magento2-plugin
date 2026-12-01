<?php

/**
 * Checkout.com
 * Authorized and regulated as an electronic money institution
 * by the UK Financial Conduct Authority (FCA) under number 900816.
 *
 * PHP version 8
 *
 * @category  Magento2
 * @package   Checkout.com
 * @author    Platforms Development Team <platforms@checkout.com>
 * @copyright 2010-present Checkout.com all rights reserved
 * @license   https://opensource.org/licenses/mit-license.html MIT License
 * @link      https://docs.checkout.com/
 */

declare(strict_types=1);

namespace CheckoutCom\Magento2\Test\Unit\Model\Formatter;

use CheckoutCom\Magento2\Model\Formatter\PriceFormatter;
use CheckoutCom\Magento2\Provider\CurrenciesSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PriceFormatter::class)]
class PriceFormatterTest extends TestCase
{
    private const CURRENCIES_X1 = 'BIF,DJF,GNF,ISK,KMF,XAF,CLF,XPF,JPY,PYG,RWF,KRW,VUV,VND,XOF';
    private const CURRENCIES_X1000 = 'BHD,LYD,JOD,KWD,OMR,TND';

    #[DataProvider('amountProvider')]
    public function testFormatsAmountForGateway(float|string $amount, string $currency, float $expected): void
    {
        $settings = $this->createStub(CurrenciesSettings::class);
        $settings->method('getCurrenciesX1Table')->willReturn(explode(',', self::CURRENCIES_X1));
        $settings->method('getCurrenciesX1000Table')->willReturn(explode(',', self::CURRENCIES_X1000));

        $formatter = new PriceFormatter($settings);

        $this->assertSame($expected, $formatter->getFormattedPrice($amount, $currency));
    }

    /**
     * @return array<string, array{float|string, string, float}>
     */
    public static function amountProvider(): array
    {
        return [
            // AMT-01
            'EUR 19.75' => [19.75, 'EUR', 1975.0],
            // AMT-01
            'EUR zero' => [0.0, 'EUR', 0.0],
            // AMT-01
            'EUR 19.75 as string' => ['19.75', 'EUR', 1975.0],
            // AMT-01
            'JPY 1000' => [1000.0, 'JPY', 1000.0],
            // AMT-01
            'EUR 10.005 rounds up' => [10.005, 'EUR', 1001.0],
            // AMT-01
            'EUR 10.004 rounds down' => [10.004, 'EUR', 1000.0],
            // AMT-01
            'KWD 1.23' => [1.23, 'KWD', 1230.0],
            // AMT-01
            'XXX unknown' => [10, 'XXX', 1000.0],
        ];
    }
}

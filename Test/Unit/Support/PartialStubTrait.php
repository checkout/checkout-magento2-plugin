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

namespace CheckoutCom\Magento2\Test\Unit\Support;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Builds partial test doubles (original constructor skipped, only the listed methods replaced)
 * that count as stubs on PHPUnit 12 and fall back to the mock builder on PHPUnit 10.5,
 * where no stub builder exists.
 */
trait PartialStubTrait
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<int, string> $methods Methods to replace (the other ones keep their original behaviour)
     *
     * @return T&Stub
     */
    private function createPartialStub(string $class, array $methods = []): Stub
    {
        if (method_exists(TestCase::class, 'getStubBuilder')) {
            return static::getStubBuilder($class)
                ->disableOriginalConstructor()
                ->onlyMethods($methods)
                ->getStub();
        }

        return $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods($methods)
            ->getMock();
    }
}

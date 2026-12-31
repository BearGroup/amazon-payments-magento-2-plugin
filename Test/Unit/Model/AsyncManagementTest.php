<?php
/**
 * Copyright © Amazon.com, Inc. or its affiliates. All Rights Reserved.
 *
 * Licensed under the Apache License, Version 2.0 (the "License").
 * You may not use this file except in compliance with the License.
 * A copy of the License is located at
 *
 *  http://aws.amazon.com/apache2.0
 *
 * or in the "license" file accompanying this file. This file is distributed
 * on an "AS IS" BASIS, WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either
 * express or implied. See the License for the specific language governing
 * permissions and limitations under the License.
 */
namespace Amazon\Pay\Test\Unit\Model;

use Amazon\Pay\Api\Data\AsyncInterfaceFactory;
use Amazon\Pay\Model\Async;
use Amazon\Pay\Model\AsyncManagement;
use Amazon\Pay\Model\ResourceModel\Async\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Queue of the async process
 */
class AsyncManagementTest extends TestCase
{
    /**
     * @dataProvider waitingRowsProvider
     */
    #[DataProvider('waitingRowsProvider')]
    public function testAuthorizationWaitsInTheQueueOnce($waitingRows, $saves)
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn($waitingRows);
        $async = $this->createMock(Async::class);
        $async->method('getCollection')->willReturn($collection);
        $async->method('setPendingId')->willReturnSelf();
        $async->method('setPendingAction')->willReturnSelf();
        $async->expects($this->exactly($saves))->method('save');
        $factory = $this->getMockBuilder(AsyncInterfaceFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $factory->method('create')->willReturn($async);

        (new AsyncManagement($factory))->queuePendingAuthorization('charge-1');
    }

    public static function waitingRowsProvider(): array
    {
        return ['not queued' => [0, 1], 'already queued' => [1, 0]];
    }
}

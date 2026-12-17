<?php

declare(strict_types=1);

use App\Events\Commerce\OrderCreatedEvent;
use App\Jobs\Commerce\SendOrderCreatedMerchantPushJob;
use App\Listeners\Commerce\OrderCreatedListener;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

it('encola SendOrderCreatedMerchantPushJob en la cola notifications al crearse una orden', function (): void {
    Queue::fake();

    $orderId = (string) Str::uuid();
    $tenantUuid = (string) Str::uuid();

    $listener = new OrderCreatedListener();
    $listener->handle(new OrderCreatedEvent($orderId, $tenantUuid));

    Queue::assertPushedOn('notifications', SendOrderCreatedMerchantPushJob::class, function (SendOrderCreatedMerchantPushJob $job) use ($orderId, $tenantUuid): bool {
        return $job->orderId === $orderId && $job->tenantUuid === $tenantUuid;
    });
});

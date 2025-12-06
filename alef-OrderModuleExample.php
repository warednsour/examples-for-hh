<?php

namespace App\Modules\Orders;

use App\Models\User;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Example Laravel Order Processing Module
 * Clean architecture: Controller → Service → DTO → Domain Logic → Queue
 */
class OrderController
{
    public function process(OrderData $data)
    {
        try {
            $order = (new OrderService())->handle($data);

            // Dispatch async notifications
            SendOrderNotification::dispatch($order);

            return response()->json(['status' => 'success', 'order' => $order]);
        } catch (OrderException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            Log::error('Order fatal error', ['error' => $e->getMessage()]);
            return response()->json(['status' => 'error'], 500);
        }
    }
}

/**
 * Order Service
 */
class OrderService
{
    public function handle(OrderData $data)
    {
        return DB::transaction(function () use ($data) {

            // Lock user row for safe financial update
            $user = User::lockForUpdate()->findOrFail($data->user_id);

            if ($user->balance < $data->amount) {
                throw new OrderException('Недостаточно средств');
            }

            // Deduct from balance
            $user->balance -= $data->amount;
            $user->save();

            // Perform profit distribution
            ProfitDistributor::distribute($user, $data->amount);

            // Log transaction
            $tx = Transaction::create([
                'user_id'  => $user->id,
                'amount'   => $data->amount,
                'type'     => 'order_payment',
                'status'   => 'success',
            ]);

            // Optional external API call
            $this->notifyExternalSystem($tx);

            return $tx;
        });
    }

    protected function notifyExternalSystem(Transaction $tx)
    {
        try {
            Http::timeout(5)->post('https://external-system/api/notify', [
                'transaction_id' => $tx->id,
                'amount'         => $tx->amount,
            ]);
        } catch (\Throwable $e) {
            Log::warning('External notify failed', ['error' => $e->getMessage()]);
        }
    }
}

/**
 * Profit Distribution Domain Logic
 */
class ProfitDistributor
{
    public static function distribute(User $user, float $amount)
    {
        $parts = [
            'platform' => $amount * 0.05,
            'partner'  => $amount * 0.10,
            'seller'   => $amount * 0.15,
        ];

        foreach ($parts as $role => $profit) {
            Log::info("Profit assigned", [
                'user_id' => $user->id,
                'role'    => $role,
                'amount'  => $profit,
            ]);
        }

        return true;
    }
}

/**
 * Data Transfer Object (DTO)
 */
class OrderData
{
    public int $user_id;
    public float $amount;

    public function __construct(array $payload)
    {
        $this->user_id = $payload['user_id'];
        $this->amount  = $payload['amount'];
    }
}

/**
 * Domain Exception
 */
class OrderException extends \Exception {}

/**
 * Queue Job
 */
class SendOrderNotification implements ShouldQueue
{
    public function __construct(public Transaction $transaction) {}

    public function handle()
    {
        Log::info('Sending order notification', [
            'transaction_id' => $this->transaction->id,
        ]);
    }
}

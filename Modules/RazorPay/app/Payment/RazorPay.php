<?php

namespace Modules\RazorPay\Payment;

use Exception;
use Razorpay\Api\Api;
use App\Enums\PaymentStatus;
use App\Http\Traits\PaymentTrait;
use App\Models\PaymentTransactions;
use App\Http\Traits\TransactionsTrait;
use Illuminate\Support\Facades\DB;
use Jackiedo\DotenvEditor\Facades\DotenvEditor;
use Modules\RazorPay\Enums\RazorPayEvent;

class RazorPay
{
    use PaymentTrait, TransactionsTrait;

    public static function getProvider()
    {
        return new Api(self::setting('RAZORPAY_KEY'), self::setting('RAZORPAY_SECRET'));
    }

    public static function setting(string $key): ?string
    {
        return env($key) ?? (DotenvEditor::getKeys([$key])[$key]['value'] ?? null);
    }

    public static function getIntent($obj, $request)
    {
        try {
            $paymentTransaction = PaymentTransactions::updateOrCreate([
                'item_id' => $obj?->id,
                'type' => $request->type,
                'is_verified' => false,
            ], [
                'item_id' => $obj?->id,
                'transaction_id' => uniqid(),
                'amount' => $obj?->total,
                'payment_method' => config('razorpay.name'),
                'payment_status' => PaymentStatus::PENDING,
                'type' => $request->type,
                'request_type' => $request->request_type,
                'redirect_url' => $request->redirect_url
            ]);

            $provider = self::getProvider();
            $transaction = $provider->paymentLink->create([
                'notes' => [
                    'item_id' => $obj->id,
                    'type' => $request->type,
                ],
                'amount' => (int) round((float) str_replace(',', '', currencyConvert($request->currency_code ?? getDefaultCurrencyCode(), $obj?->total)) * 100),
                'currency' => $request->currency_code ?? getDefaultCurrencyCode(),
                'callback_url' => route('razorpay.status', ['item_id' => $obj?->id, 'type' => $request->type]),
                'callback_method' => 'get',
                'description' => 'Order From '.config('app.name'),
            ]);

            if ($transaction) {
                self::updatePaymentTransactionId($paymentTransaction, $transaction?->id);

                return [
                    'item_id' => $obj?->id,
                    'url' => $transaction->short_url,
                    'transaction_id' => $transaction->id,
                    'is_redirect' => true,
                    'type' => $request->type,
                ];
            }

            throw new Exception( 'Unable to create a Razorpay payment link', 500);
        } catch (Exception $e) {

            self::updatePaymentStatus($paymentTransaction ?? null, PaymentStatus::FAILED);
            throw new Exception($e->getMessage(), $e->getCode());
        }
    }

    public static function status($request)
    {
        $linkId = $request->input('razorpay_payment_link_id');
        abort_unless(is_string($linkId) && $linkId !== '', 400);

        $payment = self::transactionForLink($linkId)
            ->where('type', $request->input('type'))
            ->where('item_id', $request->input('item_id'))
            ->firstOrFail();

        $link = self::getProvider()->paymentLink->fetch($payment->transaction_id);
        $status = match ($link->status) {
            RazorPayEvent::COMPLETED => PaymentStatus::COMPLETED,
            RazorPayEvent::FAILED => PaymentStatus::FAILED,
            'cancelled' => PaymentStatus::CANCELLED,
            'expired' => PaymentStatus::EXPIRED,
            default => PaymentStatus::PENDING,
        };

        return self::recordStatus($payment, $status);
    }

    public static function webhook($request)
    {
        $secret = self::setting('RAZORPAY_WEBHOOK_SECRET_KEY');
        $signature = (string) $request->header('X-Razorpay-Signature');
        $body = $request->getContent();
        abort_if($secret === null || $secret === '', 503);
        abort_unless(hash_equals(hash_hmac('sha256', $body, $secret), $signature), 401);

        $event = json_decode($body, true);
        abort_unless(is_array($event) && is_string($event['event'] ?? null), 400);
        $status = match ($event['event']) {
            RazorPayEvent::PAID => PaymentStatus::COMPLETED,
            RazorPayEvent::PARTIALLY_PAID => PaymentStatus::PENDING,
            RazorPayEvent::CANCELLED => PaymentStatus::CANCELLED,
            RazorPayEvent::EXPIRED => PaymentStatus::EXPIRED,
            default => null,
        };
        if ($status === null) {
            return response()->noContent();
        }

        $link = data_get($event, 'payload.payment_link.entity');
        $linkId = $link['id'] ?? null;
        abort_unless(is_string($linkId) && $linkId !== '', 400);
        $payment = self::transactionForLink($linkId)->first();
        abort_if($payment === null, 404);

        self::recordStatus($payment, $status);

        return response()->noContent();
    }

    private static function transactionForLink(string $linkId)
    {
        return PaymentTransactions::where('transaction_id', $linkId)
            ->where('payment_method', config('razorpay.name'));
    }

    private static function recordStatus(PaymentTransactions $payment, string $status)
    {
        return DB::transaction(function () use ($payment, $status) {
            $transaction = self::transactionForLink($payment->transaction_id)->lockForUpdate()->firstOrFail();
            $terminal = in_array($transaction->payment_status, [
                PaymentStatus::COMPLETED,
                PaymentStatus::CANCELLED,
                PaymentStatus::EXPIRED,
                PaymentStatus::REFUNDED,
            ], true);
            if ($transaction->is_verified || ($terminal && $status !== PaymentStatus::COMPLETED)
                || $transaction->payment_status === PaymentStatus::REFUNDED) {
                $status = $transaction->payment_status;
            }

            return self::updatePaymentStatus($transaction, $status);
        });
    }
}

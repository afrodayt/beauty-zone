<?php

namespace App\Services\Shop;

use App\Models\ShopProduct;
use App\Models\ShopReservation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a pickup request from /kozmetika as PENDING. It holds no stock: an admin confirms it later
 * (ReservationWorkflow). Same idempotency rules as the order form: one key per submit attempt,
 * a repeated attempt gets the saved request instead of a second row.
 */
final class ReservationRequests
{
    public const PRODUCT_UNAVAILABLE = 'Tento produkt už nie je v ponuke.';

    public const SOLD_OUT = 'Tento produkt momentálne nie je dostupný.';

    public const TOO_MANY = 'Požadovaný počet kusov momentálne nie je dostupný. Zadajte menší počet.';

    /**
     * @param  array{idempotency_key: string, product_id: int, expected_price_cents: int, expected_title: string, quantity: int, name: string, phone: string}  $data
     *
     * @throws ValidationException when the product is hidden or not available in this quantity
     * @throws ProductChangedException when the price or title differs from what the visitor confirmed
     * @throws ReservationConflictException when the key was already used for different data
     */
    public function submit(array $data): ReservationResult
    {
        $hash = self::requestHash($data);

        // A repeated attempt is answered from the saved row, even if the product has changed since.
        $existing = $this->findByKey($data['idempotency_key']);
        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        try {
            $reservation = DB::transaction(function () use ($data, $hash): ShopReservation {
                // Locked, so the price and availability checked here are the ones the request is saved with.
                $product = ShopProduct::query()->lockForUpdate()->find($data['product_id']);

                if ($product === null || ! $product->is_published) {
                    throw ValidationException::withMessages(['product_id' => self::PRODUCT_UNAVAILABLE]);
                }
                if ($product->availableQuantity() === 0) {
                    throw ValidationException::withMessages(['product_id' => self::SOLD_OUT]);
                }

                // Compared after trimming, like Laravel trims the request (TrimStrings).
                $titleChanged = trim($data['expected_title']) !== trim($product->title);
                if ($titleChanged || $data['expected_price_cents'] !== $product->price_cents) {
                    throw new ProductChangedException($product, $titleChanged);
                }
                if ($data['quantity'] > $product->availableQuantity()) {
                    throw ValidationException::withMessages(['quantity' => self::TOO_MANY]);
                }

                return ShopReservation::query()->create([
                    'idempotency_key' => $data['idempotency_key'],
                    'request_hash' => $hash,
                    'product_id' => $product->id,
                    'product_title' => $product->title,
                    'price_cents' => $product->price_cents,
                    'quantity' => $data['quantity'],
                    'name' => $data['name'],
                    'phone' => $data['phone'],
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // The same attempt arrived twice at once and the other request saved it first.
            return $this->replay($this->findByKey($data['idempotency_key']) ?? throw $exception, $hash);
        } catch (ValidationException|ProductChangedException $exception) {
            // The twin of this attempt may have been saved while this one waited for the lock, and the
            // product changed right after it: the saved request is the answer, not a refusal.
            $existing = $this->findByKey($data['idempotency_key']);
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $hash);
        }

        return new ReservationResult($reservation, replayed: false);
    }

    /**
     * Fingerprint of what the visitor asked for, including the price and title they confirmed.
     *
     * @param  array<string, mixed>  $data
     */
    private static function requestHash(array $data): string
    {
        return hash('sha256', json_encode([
            $data['product_id'],
            $data['expected_price_cents'],
            $data['expected_title'],
            $data['quantity'],
            $data['name'],
            $data['phone'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function findByKey(string $key): ?ShopReservation
    {
        return ShopReservation::query()->where('idempotency_key', $key)->first();
    }

    private function replay(ShopReservation $reservation, string $hash): ReservationResult
    {
        if (! hash_equals($reservation->request_hash, $hash)) {
            throw new ReservationConflictException;
        }

        return new ReservationResult($reservation, replayed: true);
    }
}

<?php

namespace App\Enums;

/**
 * The steps of a shop order (data model, section 5; D40). A delivery goes Placed, Confirmed, (Packed), Out for
 * delivery, Delivered; a collection goes Placed, Confirmed, (Packed), Ready for collection, Collected. Packed is
 * optional. Cancelled is possible until it leaves the shop; Returned is a delivery the buyer refused or the rider
 * could not hand over. Stock is held while it is open, sold when it is delivered or collected, and released when it
 * is cancelled or returned. A part paid online starts as Awaiting payment: its stock is held, but the shop is not
 * told until the payment lands and it becomes Placed (D41). docs/orders.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/orders.ts.
 */
enum ShopOrderStatus: string
{
    case AwaitingPayment = 'Awaiting payment';
    case Placed = 'Placed';
    case Confirmed = 'Confirmed';
    case Packed = 'Packed';
    case OutForDelivery = 'Out for delivery';
    case ReadyForCollection = 'Ready for collection';
    case Delivered = 'Delivered';
    case Collected = 'Collected';
    case Cancelled = 'Cancelled';
    case Returned = 'Returned';

    /**
     * Where it may go next.
     *
     * @return list<self>
     */
    public function next(Fulfilment $fulfilment): array
    {
        $out = $fulfilment === Fulfilment::Delivery ? self::OutForDelivery : self::ReadyForCollection;

        return match ($this) {
            self::AwaitingPayment => [self::Placed, self::Cancelled],
            self::Placed => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Packed, $out, self::Cancelled],
            self::Packed => [$out, self::Cancelled],
            self::OutForDelivery => [self::Delivered, self::Returned],
            self::ReadyForCollection => [self::Collected, self::Cancelled],
            default => [],
        };
    }

    public function canMoveTo(self $to, Fulfilment $fulfilment): bool
    {
        return in_array($to, $this->next($fulfilment), true);
    }

    /** Still being worked on: its stock is held. */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::AwaitingPayment, self::Placed, self::Confirmed, self::Packed, self::OutForDelivery, self::ReadyForCollection];
    }

    /** Handed to the buyer: its stock is sold. */
    public function isCompleted(): bool
    {
        return $this === self::Delivered || $this === self::Collected;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

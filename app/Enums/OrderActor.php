<?php

namespace App\Enums;

/** Who moved a shop order on: the buyer, the shop's people, Kheengz's people, or the system (a timeout). */
enum OrderActor: string
{
    case Buyer = 'Buyer';
    case Shop = 'Shop';
    case Kheengz = 'Kheengz';
    case Automatic = 'Automatic';
}

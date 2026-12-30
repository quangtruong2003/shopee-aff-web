<?php

namespace App\Support;

enum ShopeeOfferMissStage: string
{
    case Lookup = 'lookup';
    case Transport = 'transport';
    case Direct = 'direct';
    case Worker = 'worker';
    case Comparison = 'comparison';
    case Metadata = 'metadata';
}

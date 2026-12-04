<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rules\Unique;

class UpdateGearItemRequest extends GearItemRequest
{
    protected function sensorSerialUniqueRule(): Unique
    {
        return parent::sensorSerialUniqueRule()->ignore($this->route('gearItem'));
    }
}

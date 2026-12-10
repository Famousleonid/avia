<?php

namespace App\Exceptions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PartVariantGroupConflictException extends ValidationException
{
    public function __construct(public readonly int $componentId, public readonly array $groupIds, public readonly string $scope)
    {
        $validator = Validator::make([], []);
        $validator->errors()->add('part_groups', "Component #{$componentId} belongs to multiple variant groups. Review Part Groups before printing.");
        parent::__construct($validator);
    }
}

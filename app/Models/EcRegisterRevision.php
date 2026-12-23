<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcRegisterRevision extends Model
{
    use SoftDeletes;

    protected $fillable = ['approval_number', 'sent_on', 'issue_date', 'received_on', 'notes', 'ec_fee'];

    protected $casts = ['sent_on' => 'date', 'issue_date' => 'date', 'received_on' => 'date', 'version' => 'integer',
        'approval_choice' => 'array', 'ec_fee' => 'decimal:2'];

    public function correspondenceLabel(): string
    {
        return $this->received_on ? 'Received' : ($this->sent_on ? 'Sent, awaiting reply' : 'Draft');
    }
}

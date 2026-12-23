<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcRepairLink extends Model
{
    public $timestamps = false;

    protected $fillable = ['specification_id', 'position', 'repair_name', 'repair_description'];
    protected $casts = ['specification_id' => 'integer', 'position' => 'integer'];

    public function label(): string
    {
        $label = '';
        for ($n = $this->position; $n > 0; $n = intdiv($n - 1, 26)) {
            $label = chr(65 + ($n - 1) % 26).$label;
        }

        return $label;
    }

    public function line(bool $lettered): string
    {
        return ($lettered ? $this->label().'. ' : '').$this->repair_name
            .(filled($this->repair_description) ? ' · '.$this->repair_description : '');
    }
}

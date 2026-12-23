<?php

namespace Tests\Unit;

use App\Support\LogCardPrintPagination;
use PHPUnit\Framework\TestCase;

class LogCardPrintPaginationTest extends TestCase
{
    public function test_print_moves_the_entire_second_actuator_to_the_continuation_page(): void
    {
        $heading = ['row_type' => 'manual'];
        $left = array_fill(0, 5, ['log_card_position' => 'LH']);
        $right = array_fill(0, 5, ['log_card_position' => 'RH']);

        $pages = (new LogCardPrintPagination)->paginate([$heading, ...$left, ...$right], 9, 20);

        $this->assertSame([[$heading, ...$left], $right], array_column($pages, 'rows'));
        $this->assertSame([3, 15], array_column($pages, 'blank_count'));
    }

    public function test_weighted_qa_pages_keep_each_position_together(): void
    {
        $left = [['log_card_position' => 'LH', 'units' => 3], ...array_fill(0, 4, ['log_card_position' => 'LH', 'units' => 1])];
        $right = array_fill(0, 4, ['log_card_position' => 'RH', 'units' => 2]);

        $pages = (new LogCardPrintPagination)->paginate([...$left, ...$right], 14, 14, fn ($row) => $row['units']);

        $this->assertSame([$left, $right], array_column($pages, 'rows'));
        $this->assertSame([7, 6], array_column($pages, 'blank_count'));
    }

    public function test_ordinary_rows_and_oversized_groups_keep_their_original_order(): void
    {
        $plain = array_map(fn ($id) => ['id' => $id], range(1, 8));
        $oversized = array_map(fn ($id) => ['id' => $id, 'log_card_position' => 'LH'], range(1, 8));
        $paginator = new LogCardPrintPagination;

        $this->assertSame(array_chunk($plain, 3), array_column($paginator->paginate($plain, 3, 3), 'rows'));
        $this->assertSame(array_chunk($oversized, 3), array_column($paginator->paginate($oversized, 3, 3), 'rows'));
    }
}

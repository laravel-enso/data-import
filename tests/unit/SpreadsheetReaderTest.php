<?php

namespace LaravelEnso\DataImport\Tests\Unit;

use LaravelEnso\DataImport\Services\Readers\CSV;
use LaravelEnso\DataImport\Services\Readers\XLSX;
use LaravelEnso\DataImport\Services\Sanitizers\Sanitize;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SpreadsheetReaderTest extends TestCase
{
    #[Test]
    public function it_respects_custom_csv_delimiters_and_enclosures(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'csv');

        try {
            file_put_contents($file, "Full Name;Code\n'Adams; Jane';42\n");
            $reader = new CSV($file, ';', "'");
            $rows = $reader->rowIterator();

            $this->assertSame(['full_name', 'code'], Sanitize::header($rows->current())->all());
            $rows->next();
            $this->assertSame(['Adams; Jane', '42'], Sanitize::cells(Sanitize::rowCells($rows->current()), 2));
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function it_reads_xlsx_headers_and_pads_short_rows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx');

        try {
            $writer = new Writer();
            $writer->openToFile($file);
            $writer->getCurrentSheet()->setName('Orders');
            $writer->addRow(Row::fromValues(['Order Number', 'Notes']));
            $writer->addRow(Row::fromValues([42]));
            $writer->close();

            $reader = new XLSX($file);
            $rows = $reader->rowIterator('orders');

            $this->assertSame(['order_number', 'notes'], Sanitize::header($rows->current())->all());
            $rows->next();
            $this->assertSame([42, null], Sanitize::cells(Sanitize::rowCells($rows->current()), 2));
        } finally {
            unlink($file);
        }
    }
}

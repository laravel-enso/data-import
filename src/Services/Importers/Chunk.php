<?php

namespace LaravelEnso\DataImport\Services\Importers;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelEnso\DataImport\Contracts\Authenticates;
use LaravelEnso\DataImport\Contracts\Authorizes;
use LaravelEnso\DataImport\Contracts\Importable;
use LaravelEnso\DataImport\Exceptions\Import as Exception;
use LaravelEnso\DataImport\Models\Chunk as Model;
use LaravelEnso\DataImport\Models\Import;
use LaravelEnso\DataImport\Models\RejectedChunk;
use LaravelEnso\DataImport\Services\Validators\Row;
use LaravelEnso\Helpers\Services\Obj;
use Symfony\Component\Console\Output\ConsoleOutput;
use Throwable;

class Chunk
{
    private Import $import;
    private Importable $importer;
    private RejectedChunk $rejectedChunk;
    private ConsoleOutput $output;

    public function __construct(private Model $chunk)
    {
        $this->import = $this->chunk->import;
        $this->importer = $this->chunk->importer();
        $this->rejectedChunk = $this->rejectedChunk();
        $this->output = new ConsoleOutput();
    }

    public function handle(): void
    {
        $this->authenticate()
            ->authorize();

        Collection::wrap($this->chunk->rows)
            ->each(fn ($row) => $this->process($row));

        $this->dumpRejected()
            ->updateProgress();

        $this->chunk->delete();
    }

    private function authenticate(): self
    {
        if ($this->importer instanceof Authenticates) {
            Auth::setUser($this->import->createdBy);
        }

        return $this;
    }

    private function authorize(): void
    {
        $unauthorized = $this->importer instanceof Authorizes
            && !$this->importer->authorizes($this->import);

        if ($unauthorized) {
            throw Exception::unauthorized();
        }
    }

    private function process(array $row): void
    {
        $rowObj = $this->row($row);
        $validator = new Row($rowObj, $this->chunk);

        if ($validator->passes()) {
            $this->import($rowObj);
        } else {
            $row[] = $validator->errors()->implode(' | ');
            $this->rejectedChunk->add($row);
        }
    }

    private function row(array $row): Obj
    {
        return new Obj(array_combine($this->chunk->header, $row));
    }

    private function import(Obj $row): void
    {
        try {
            DB::connection($this->import->getConnectionName())
                ->transaction(fn () => $this->importer->run($row, $this->import));
        } catch (Throwable $throwable) {
            $row = $row->values()->toArray();
            $row[] = Config::get('enso.imports.unknownError');
            $this->rejectedChunk->add($row);

            $error = App::isProduction() || App::runningInConsole()
                ? $throwable->getMessage()
                : "{$throwable->getMessage()} {$throwable->getTraceAsString()}";

            Log::debug($error);

            if (App::runningInConsole()) {
                $this->output->writeln("<error>{$throwable->getMessage()}</error>");
            }
        }
    }

    private function dumpRejected(): self
    {
        if (!$this->rejectedChunk->empty()) {
            $this->rejectedChunk->save();
        }

        return $this;
    }

    private function updateProgress(): void
    {
        $total = $this->chunk->count();
        $failed = $this->rejectedChunk->count();

        DB::connection($this->import->getConnectionName())
            ->transaction(fn () => $this->import->newQuery()
                ->lockForUpdate()
                ->whereKey($this->import->id)
                ->firstOrFail()
                ->updateProgress($total - $failed, $failed));
    }

    private function rejectedChunk(): RejectedChunk
    {
        return $this->import->rejectedChunks()->make([
            'sheet' => $this->chunk->sheet,
            'header' => $this->chunk->header,
            'rows' => [],
        ]);
    }
}

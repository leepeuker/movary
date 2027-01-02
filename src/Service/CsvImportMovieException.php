<?php declare(strict_types=1);

namespace Movary\Service;

use RuntimeException;
use Throwable;

class CsvImportMovieException extends RuntimeException
{
    public function __construct(private readonly int $recordNumber, ?Throwable $previous = null)
    {
        parent::__construct('Could not resolve the movie at CSV record ' . $recordNumber, 0, $previous);
    }

    public function getRecordNumber() : int
    {
        return $this->recordNumber;
    }
}

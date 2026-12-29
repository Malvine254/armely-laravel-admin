<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class BoundedResponseStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(private int $maxBytes)
    {
        $this->stream = Utils::streamFor();
    }

    public function write($string): int
    {
        if (strlen($string) > $this->maxBytes - $this->written) {
            throw new RuntimeException('Remote response exceeds the permitted size.');
        }

        $written = $this->stream->write($string);
        $this->written += $written;

        return $written;
    }
}

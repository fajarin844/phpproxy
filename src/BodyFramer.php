<?php

declare(strict_types=1);

/**
 * Pelacak framing body HTTP (Content-Length / chunked / sampai-koneksi-tutup).
 *
 * Data tetap diteruskan apa adanya (pass-through); kelas ini hanya menghitung
 * kapan body selesai agar proxy tahu kapan boleh memproses pesan berikutnya.
 */
final class BodyFramer
{
    public const NONE = 'none';
    public const LENGTH = 'length';
    public const CHUNKED = 'chunked';
    public const CLOSE = 'close';

    private string $mode = self::NONE;
    private int $remaining = 0;
    private bool $done = false;

    // Status untuk mode chunked (framing mentah diteruskan apa adanya).
    private string $chunkState = 'size';
    private int $chunkRemain = 0;
    private string $scratch = '';
    private string $crlfScratch = '';

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function forRequest(array $headers): self
    {
        $framer = new self();
        if (Http::isChunked($headers)) {
            $framer->mode = self::CHUNKED;

            return $framer;
        }
        $length = Http::contentLength($headers);
        if ($length === null || $length === 0) {
            $framer->done = true;

            return $framer;
        }
        $framer->mode = self::LENGTH;
        $framer->remaining = $length;

        return $framer;
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function forResponse(array $headers, string $method, int $status): self
    {
        $framer = new self();

        // Tanpa body menurut spesifikasi HTTP.
        if ($method === 'HEAD' || $status === 204 || $status === 304 || ($status >= 100 && $status < 200)) {
            $framer->done = true;

            return $framer;
        }

        if (Http::isChunked($headers)) {
            $framer->mode = self::CHUNKED;

            return $framer;
        }

        $length = Http::contentLength($headers);
        if ($length !== null) {
            if ($length === 0) {
                $framer->done = true;
            } else {
                $framer->mode = self::LENGTH;
                $framer->remaining = $length;
            }

            return $framer;
        }

        $framer->mode = self::CLOSE;

        return $framer;
    }

    public static function empty(): self
    {
        $framer = new self();
        $framer->done = true;

        return $framer;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function remaining(): int
    {
        return $this->remaining;
    }

    /**
     * Beri data mentah; kembalikan [bytes diteruskan, sisa yang bukan body].
     *
     * @return array{0:string,1:string}
     */
    public function feed(string $data): array
    {
        if ($this->done || $data === '') {
            return ['', $data];
        }

        switch ($this->mode) {
            case self::LENGTH:
                if (strlen($data) < $this->remaining) {
                    $this->remaining -= strlen($data);

                    return [$data, ''];
                }
                $forward = substr($data, 0, $this->remaining);
                $leftover = substr($data, $this->remaining);
                $this->remaining = 0;
                $this->done = true;

                return [$forward, $leftover];

            case self::CHUNKED:
                $this->trackChunked($data);

                return [$data, ''];

            case self::CLOSE:
                return [$data, ''];

            default:
                return ['', $data];
        }
    }

    /** Tandai selesai (mis. EOF koneksi pada mode close). */
    public function finish(): void
    {
        $this->done = true;
        $this->remaining = 0;
    }

    private function trackChunked(string $data): void
    {
        $i = 0;
        $len = strlen($data);

        while ($i < $len && !$this->done) {
            switch ($this->chunkState) {
                case 'size':
                    $nl = strpos($data, "\r\n", $i);
                    if ($nl === false) {
                        $this->scratch .= substr($data, $i);
                        $i = $len;
                        break;
                    }
                    $this->scratch .= substr($data, $i, $nl - $i);
                    $i = $nl + 2;
                    $size = (int) hexdec(trim(explode(';', $this->scratch)[0]));
                    $this->scratch = '';
                    if ($size === 0) {
                        $this->chunkState = 'trailer';
                    } else {
                        $this->chunkRemain = $size;
                        $this->chunkState = 'data';
                    }
                    break;

                case 'data':
                    $take = min($this->chunkRemain, $len - $i);
                    $this->chunkRemain -= $take;
                    $i += $take;
                    if ($this->chunkRemain === 0) {
                        $this->chunkState = 'data_crlf';
                        $this->crlfScratch = '';
                    }
                    break;

                case 'data_crlf':
                    $need = 2 - strlen($this->crlfScratch);
                    $take = min($need, $len - $i);
                    $this->crlfScratch .= substr($data, $i, $take);
                    $i += $take;
                    if (strlen($this->crlfScratch) === 2) {
                        $this->crlfScratch = '';
                        $this->chunkState = 'size';
                    }
                    break;

                case 'trailer':
                    $nl = strpos($data, "\r\n", $i);
                    if ($nl === false) {
                        $this->scratch .= substr($data, $i);
                        $i = $len;
                        break;
                    }
                    $line = $this->scratch . substr($data, $i, $nl - $i);
                    $i = $nl + 2;
                    $this->scratch = '';
                    if ($line === '') {
                        $this->done = true;
                    }
                    break;

                default:
                    $i = $len;
            }
        }
    }
}

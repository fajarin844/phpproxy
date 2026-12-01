<?php

declare(strict_types=1);

/**
 * Pembaca HTTP/1.x streaming di atas socket non-blocking.
 *
 * Menyimpan byte sisa (pipelining) di $buffer dan menyediakan:
 *  - readHead(): membaca start-line + header
 *  - readRaw():  membaca potongan body mentah
 *  - prepend():  mengembalikan byte yang ternyata bukan bagian body
 *
 * Pelacakan framing body dilakukan oleh BodyFramer.
 */
final class HttpStreamParser
{
    private string $buffer = '';
    private bool $eof = false;

    public function __construct(
        private $stream,
        private int $idleTimeout = 120,
        private int $maxHeaderBytes = Http::MAX_HEADER_BYTES
    ) {
        stream_set_blocking($this->stream, false);
    }

    public function stream()
    {
        return $this->stream;
    }

    public function buffered(): string
    {
        return $this->buffer;
    }

    public function prepend(string $data): void
    {
        if ($data !== '') {
            $this->buffer = $data . $this->buffer;
        }
    }

    public function hasBuffered(): bool
    {
        return $this->buffer !== '';
    }

    /**
     * Baca header HTTP. Null bila koneksi ditutup bersih sebelum ada data.
     *
     * @return array{start:string,headers:array<int,array{0:string,1:string}>}|null
     */
    public function readHead(): ?array
    {
        while (($pos = strpos($this->buffer, "\r\n\r\n")) === false) {
            if (strlen($this->buffer) > $this->maxHeaderBytes) {
                throw new ProtocolException('Header HTTP terlalu besar', 431);
            }
            $chunk = $this->fill();
            if ($chunk === null) {
                if (trim($this->buffer) === '') {
                    $this->buffer = '';

                    return null;
                }
                throw new ProtocolException('Koneksi ditutup sebelum header lengkap');
            }
            $this->buffer .= $chunk;
        }

        $head = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos + 4);

        $lines = explode("\r\n", $head);
        $start = trim((string) array_shift($lines));
        if ($start === '' || str_contains($start, "\0")) {
            throw new ProtocolException('Start-line HTTP tidak valid');
        }

        return ['start' => $start, 'headers' => Http::parseHeaders($lines)];
    }

    /**
     * Baca potongan data mentah (dari buffer dulu, lalu socket).
     * Null bila EOF atau idle timeout.
     */
    public function readRaw(int $max = 65536, ?float $timeout = null): ?string
    {
        if ($this->buffer !== '') {
            $chunk = substr($this->buffer, 0, $max);
            $this->buffer = substr($this->buffer, $max);

            return $chunk;
        }

        return $this->fill($max, $timeout);
    }

    public function eof(): bool
    {
        return $this->eof;
    }

    /**
     * Isi buffer dari socket; null bila EOF/timeout.
     */
    private function fill(int $max = 65536, ?float $timeout = null): ?string
    {
        if ($this->eof) {
            return null;
        }

        $timeout = $timeout ?? (float) $this->idleTimeout;
        $deadline = microtime(true) + $timeout;

        while (true) {
            $data = @fread($this->stream, $max);
            if ($data === false) {
                $this->eof = true;

                return null;
            }

            if ($data !== '') {
                return $data;
            }

            $meta = stream_get_meta_data($this->stream);
            if (!empty($meta['eof'])) {
                $this->eof = true;

                return null;
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            usleep(2000);
        }
    }
}

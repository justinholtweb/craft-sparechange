<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\gateways\http;

use craft\helpers\Json;

/**
 * A gateway's HTTP answer, reduced to what the gateway classes read.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class HttpResponse
{
    /**
     * @param array<string,string> $headers Lower-cased names.
     */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
    ) {
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        $data = Json::decodeIfJson($this->body);

        return is_array($data) ? $data : [];
    }
}

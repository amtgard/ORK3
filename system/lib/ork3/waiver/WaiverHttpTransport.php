<?php

/**
 * Digital waivers: the one HTTP seam the SmartWaiver client talks through, so
 * tests can swap in a fake and never open a socket.
 */
interface WaiverHttpTransport
{
    /**
     * @param array<int,string> $headers raw header lines, e.g. 'Accept: application/json'
     * @return array{Status:int, Headers:array<string,string>, Body:string, Error:?string}
     *         header names lowercased; Status 0 plus Error on a transport failure
     */
    public function request(string $method, string $url, array $headers, ?string $body): array;
}

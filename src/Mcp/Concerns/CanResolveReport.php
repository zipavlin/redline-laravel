<?php

namespace Zipavlin\Redline\Mcp\Concerns;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Zipavlin\Redline\Models\Report;

/**
 * Report addressing for the MCP tools: the last UUID in a `url` address is the report id,
 * and an unknown or unparseable address throws an actionable InvalidArgumentException.
 */
trait CanResolveReport
{
    /**
     * Exactly one of `report` / `url` must be supplied.
     */
    protected function resolveReport(mixed $reportAddress, mixed $urlAddress): Report
    {
        if ($reportAddress !== null && $urlAddress !== null) {
            throw new InvalidArgumentException(
                'Provide either [report] (a report UUID) or [url] (a report address) - not both.'
            );
        }

        if ($reportAddress === null && $urlAddress === null) {
            throw new InvalidArgumentException(
                'Provide [report] (a report UUID) or [url] (a report address whose trailing UUID is a report id).'
            );
        }

        $source = 'report';
        $address = $reportAddress;

        if ($urlAddress !== null) {
            $source = 'url';
            $address = $urlAddress;
        }

        $id = $source === 'report'
            ? self::reportIdFromId($address)
            : self::reportIdFromUrl($address);

        if ($id === null) {
            throw new InvalidArgumentException(
                'The ['.$source.'] value ['.self::addressLabel($address).'] does not address a report'
                .' - a report address must be a UUID or a link whose trailing UUID is one.'
            );
        }

        $report = app(Report::class)->withTrashed()->find($id);

        if ($report === null) {
            throw new InvalidArgumentException('No report found for ['.$id.'].');
        }

        return $report;
    }

    /** A well-formed report id, or null. */
    private static function reportIdFromId(mixed $address): ?string
    {
        if (! is_string($address) || ! Str::isUuid($address)) {
            return null;
        }

        return $address;
    }

    private static function reportIdFromUrl(mixed $address): ?string
    {
        if (! is_string($address)) {
            return null;
        }

        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $address, $matches);

        $ids = $matches[0];

        return $ids === [] ? null : $ids[count($ids) - 1];
    }

    private static function addressLabel(mixed $address): string
    {
        return is_string($address) ? $address : '{'.gettype($address).'}';
    }
}

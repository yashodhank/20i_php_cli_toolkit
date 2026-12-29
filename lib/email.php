<?php
/**
 * Shared helpers for managing 20i email forwarders.
 *
 * This file is part of a software project licensed under the
 * GNU General Public License v3.0.
 *
 * Copyright (C) 2026 Stephen Amerige
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Original Author: Stephen Amerige, Raleigh, North Carolina
 * Created: August 30, 2026
 */

declare(strict_types=1);

namespace SoftwareWrap\TwentyI\Email;

require_once __DIR__ . '/package.php';

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use TwentyI\API\Services;

use function SoftwareWrap\TwentyI\isValidDomain;
use function SoftwareWrap\TwentyI\normalizeDomain;
use function SoftwareWrap\TwentyI\responseToArray;

/*
 * Update state machine statuses (see runUpdateStateMachine()).
 */
const UPDATE_UPDATED = 'updated';
const UPDATE_CREATE_FAILED = 'create-failed';
const UPDATE_VERIFY_FAILED = 'verify-failed';
const UPDATE_NEEDS_MANUAL_DELETE = 'needs-manual-delete';

/**
 * Determine whether a forward subject local part denotes a catch-all.
 *
 * Catch-all forwards are out of scope for v1 and must be refused loudly.
 */
function isCatchAllSubject(string $local): bool
{
    return trim($local) === '';
}

/**
 * Determine whether a forward subject local part denotes a wildcard.
 *
 * Wildcard forwards are out of scope for v1 and must be refused loudly.
 */
function isWildcardSubject(string $local): bool
{
    return strpos($local, '*') !== false;
}

/**
 * Parse a forward subject of the form local@domain.
 *
 * The returned local part and domain are lowercased so that identical
 * subjects always compare equal. Catch-all (empty local) and wildcard (*)
 * subjects are refused: both are out of scope and mutating them by
 * accident would affect all mail for the domain.
 *
 * @return array{local:string,domain:string}
 * @throws InvalidArgumentException When the spec is not a usable subject.
 */
function parseForwardSpec(string $spec): array
{
    $spec = trim($spec);

    if ($spec === '') {
        throw new InvalidArgumentException('Empty forward spec.');
    }

    $separator = strrpos($spec, '@');

    if ($separator === false) {
        throw new InvalidArgumentException(
            "Invalid forward spec '{$spec}': expected local@domain."
        );
    }

    $local = substr($spec, 0, $separator);
    $domain = normalizeDomain(substr($spec, $separator + 1));

    if (isCatchAllSubject($local)) {
        throw new InvalidArgumentException(
            "Refusing catch-all subject '{$spec}': forwards with an empty "
            . 'local part affect all mail for the domain and are out of '
            . 'scope for this tool.'
        );
    }

    if (isWildcardSubject($local)) {
        throw new InvalidArgumentException(
            "Refusing wildcard subject '{$spec}': wildcard forwards are "
            . 'out of scope for this tool.'
        );
    }

    if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._%+-]*[A-Za-z0-9_%+-])?$/', $local) !== 1) {
        throw new InvalidArgumentException(
            "Invalid forward spec '{$spec}': the local part contains "
            . 'unsupported characters.'
        );
    }

    if (!isValidDomain($domain)) {
        throw new InvalidArgumentException(
            "Invalid forward spec '{$spec}': '{$domain}' is not a valid "
            . 'domain name.'
        );
    }

    return [
        'local' => strtolower($local),
        'domain' => $domain,
    ];
}

/**
 * Validate and normalize a forward destination address.
 *
 * The domain part is lowercased; the local part is preserved as given
 * (destination matching is done case-insensitively elsewhere). Wildcards
 * are refused everywhere, destinations included.
 *
 * @throws InvalidArgumentException When the address is not usable.
 */
function parseRemoteAddress(string $remote): string
{
    $remote = trim($remote);

    if ($remote === '') {
        throw new InvalidArgumentException('Empty destination address.');
    }

    if (strpos($remote, '*') !== false) {
        throw new InvalidArgumentException(
            "Refusing wildcard destination '{$remote}'."
        );
    }

    if (filter_var($remote, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException(
            "Invalid destination address '{$remote}'."
        );
    }

    $separator = strrpos($remote, '@');

    return substr($remote, 0, $separator + 1)
        . normalizeDomain(substr($remote, $separator + 1));
}

/**
 * Compare two email addresses or local parts case-insensitively.
 */
function sameAddress(string $left, string $right): bool
{
    return strtolower(trim($left)) === strtolower(trim($right));
}

/**
 * Build the payload that creates one email forward.
 *
 * Shape proven live by the legacy create-forward script:
 * POST /package/{packageId}/email/{domain}.
 *
 * @return array<string,mixed>
 */
function buildCreateForwardPayload(string $local, string $remote): array
{
    return [
        'new' => [
            'forward' => [
                'local' => $local,
                'remote' => $remote,
            ],
        ],
    ];
}

/**
 * Build the payload that deletes email forwards by server-assigned ID.
 *
 * LIVE-CONFIRMED 2026-08-30 (operator-authorized smoke, rays.im /
 * package 906553): the shape is a FLAT delete array of server-assigned,
 * type-prefixed IDs — the "f" prefix on forwarder IDs (versus "d" for the
 * domain object) already encodes the object type, so no nesting under
 * "forward" is used:
 *   {"delete": ["f8282897", ...]}
 * The API responds {"result":{"result":[],"name":"<domain>"}} and the
 * forward disappears from allMailForwarders immediately. The nested
 * variant {"delete":{"forward":[id,...]}} is silently ACCEPTED BUT
 * IGNORED by the API — do not regress to it.
 *
 * Every delete and update path flows through deleteForward(), which uses
 * this builder; callers verify by re-listing after the call, so a
 * silently ignored payload surfaces as a loud per-item failure rather
 * than a false success.
 *
 * @param array<int,int|string> $ids Server-assigned forwarder IDs.
 * @return array<string,mixed>
 * @throws InvalidArgumentException When no usable IDs were supplied.
 */
function buildDeleteForwardPayload(array $ids): array
{
    if ($ids === []) {
        throw new InvalidArgumentException(
            'Refusing to build a delete payload without forwarder IDs.'
        );
    }

    $cleanIds = [];

    foreach ($ids as $id) {
        if (!is_int($id) && !is_string($id)) {
            throw new InvalidArgumentException(
                'Forwarder IDs must be integers or strings.'
            );
        }

        if (is_string($id) && trim($id) === '') {
            throw new InvalidArgumentException(
                'Refusing an empty forwarder ID in a delete payload.'
            );
        }

        $cleanIds[] = $id;
    }

    return [
        'delete' => $cleanIds,
    ];
}

/**
 * Reject a swallowed 404 from the vendored REST client.
 *
 * The client converts HTTP 404 into a PHP notice and returns null
 * (REST.php). A null response therefore means "the endpoint or resource
 * was not found", never "the resource exists and is empty"; treating it
 * as an empty forwarder list would fabricate success.
 *
 * @param mixed $response Raw return value of getWithFields()/postWithFields().
 * @param string $context Human-readable description of the request.
 * @return array<mixed>
 * @throws RuntimeException When the response is null or not decodable.
 */
function assertApiResponse($response, string $context): array
{
    if ($response === null) {
        throw new RuntimeException(
            "The 20i API returned no data for {$context} (the REST client "
            . 'swallows HTTP 404 and returns null). Refusing to treat '
            . 'this as success.'
        );
    }

    return responseToArray($response);
}

/**
 * Fetch every mail forwarder on a package, keyed by domain.
 *
 * GET /package/{packageId}/allMailForwarders returns
 * {domain: [{id, local, remote}, ...], ...}.
 *
 * @return array<string,mixed>
 */
function listForwarders(Services $servicesApi, string $packageId): array
{
    $response = $servicesApi->getWithFields(
        '/package/' . rawurlencode($packageId) . '/allMailForwarders'
    );

    return assertApiResponse(
        $response,
        "allMailForwarders on package {$packageId}"
    );
}

/**
 * Extract the forwarder entries for one domain from an
 * allMailForwarders response, tolerating case/dot differences in keys.
 *
 * Entries missing local or remote are dropped (they cannot be matched
 * safely); entries missing an ID are kept with a null ID so that delete
 * paths can refuse them loudly instead of guessing.
 *
 * @param array<string,mixed> $allForwarders
 * @return array<int,array{id:int|string|null,local:string,remote:string}>
 */
function extractForwardersForDomain(array $allForwarders, string $domain): array
{
    $domain = normalizeDomain($domain);
    $entries = [];

    foreach ($allForwarders as $key => $value) {
        if (!is_string($key) || normalizeDomain($key) !== $domain) {
            continue;
        }

        if (!is_array($value)) {
            continue;
        }

        foreach ($value as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $local = isset($entry['local']) ? $entry['local'] : null;
            $remote = isset($entry['remote']) ? $entry['remote'] : null;

            if (!is_string($local) || !is_string($remote)) {
                continue;
            }

            $id = null;

            if (isset($entry['id']) && (is_int($entry['id']) || is_string($entry['id']))) {
                $id = $entry['id'];
            }

            $entries[] = [
                'id' => $id,
                'local' => $local,
                'remote' => $remote,
            ];
        }
    }

    return $entries;
}

/**
 * Find forwarder entries matching a local part and, optionally, a
 * destination. Matching is case-insensitive on both sides.
 *
 * @param array<int,array{id:int|string|null,local:string,remote:string}> $forwarders
 * @return array<int,array{id:int|string|null,local:string,remote:string}>
 */
function findForwarders(array $forwarders, string $local, ?string $remote = null): array
{
    $matches = [];

    foreach ($forwarders as $forwarder) {
        if (!sameAddress($forwarder['local'], $local)) {
            continue;
        }

        if ($remote !== null && !sameAddress($forwarder['remote'], $remote)) {
            continue;
        }

        $matches[] = $forwarder;
    }

    return $matches;
}

/**
 * List the distinct destinations among a set of forwarder entries.
 *
 * @param array<int,array{id:int|string|null,local:string,remote:string}> $forwarders
 * @return array<int,string>
 */
function distinctRemotes(array $forwarders): array
{
    $remotes = [];

    foreach ($forwarders as $forwarder) {
        $key = strtolower($forwarder['remote']);

        if (!isset($remotes[$key])) {
            $remotes[$key] = $forwarder['remote'];
        }
    }

    return array_values($remotes);
}

/**
 * Extract the server-assigned IDs from forwarder entries, refusing any
 * entry without a usable ID rather than guessing.
 *
 * @param array<int,array{id:int|string|null,local:string,remote:string}> $forwarders
 * @return array<int,int|string>
 * @throws RuntimeException When any entry lacks an ID.
 */
function forwarderIds(array $forwarders): array
{
    $ids = [];

    foreach ($forwarders as $forwarder) {
        if ($forwarder['id'] === null) {
            throw new RuntimeException(
                "Forward '{$forwarder['local']}' -> '{$forwarder['remote']}'"
                . ' carries no server-assigned ID; refusing to delete '
                . 'without one.'
            );
        }

        $ids[] = $forwarder['id'];
    }

    return $ids;
}

/**
 * Create one email forward on a package domain.
 *
 * @throws RuntimeException When the API swallows a 404 for the route.
 */
function createForward(
    Services $servicesApi,
    string $packageId,
    string $domain,
    string $local,
    string $remote
): void {
    $response = $servicesApi->postWithFields(
        '/package/' . rawurlencode($packageId)
            . '/email/' . rawurlencode($domain),
        buildCreateForwardPayload($local, $remote)
    );

    if ($response === null) {
        throw new RuntimeException(
            "The 20i API returned no data creating the forward (a 404 on "
            . "the email route for '{$domain}' was swallowed by the REST "
            . 'client). The forward was NOT created.'
        );
    }
}

/**
 * Delete email forwards by server-assigned ID.
 *
 * This is the single mutation path for forward deletion; the payload
 * shape lives only in buildDeleteForwardPayload() (CONFIRM-LIVE gate).
 * Callers must verify by re-listing afterwards.
 *
 * @param array<int,int|string> $ids
 * @throws RuntimeException When the API swallows a 404 for the route.
 */
function deleteForward(
    Services $servicesApi,
    string $packageId,
    string $domain,
    array $ids
): void {
    $response = $servicesApi->postWithFields(
        '/package/' . rawurlencode($packageId)
            . '/email/' . rawurlencode($domain),
        buildDeleteForwardPayload($ids)
    );

    if ($response === null) {
        throw new RuntimeException(
            "The 20i API returned no data deleting the forward (a 404 on "
            . "the email route for '{$domain}' was swallowed by the REST "
            . 'client). The forward was NOT deleted.'
        );
    }
}

/**
 * Run the frozen update ordering: create new -> verify -> delete old.
 *
 * The ordering is contract-frozen (section 3, Lane Email): the new
 * destination is created first and verified before the old destination
 * is touched. A failure after a successful create leaves BOTH
 * destinations active; the old one is reported for manual deletion and
 * the new one is never rolled back.
 *
 * The steps are injected as callables so the machine is unit-testable
 * without a network:
 *   $createNew  - creates the new destination; throws on failure.
 *   $verifyNew  - returns true when the new destination is confirmed
 *                 present; may throw.
 *   $deleteOld  - deletes (and verifies deletion of) the old
 *                 destination; throws on failure.
 *
 * @return array{status:string,message:string}
 */
function runUpdateStateMachine(
    callable $createNew,
    callable $verifyNew,
    callable $deleteOld
): array {
    try {
        $createNew();
    } catch (Throwable $exception) {
        return [
            'status' => UPDATE_CREATE_FAILED,
            'message' => 'create failed, nothing changed: '
                . $exception->getMessage(),
        ];
    }

    try {
        $verified = $verifyNew();
    } catch (Throwable $exception) {
        $verified = false;
    }

    if ($verified !== true) {
        return [
            'status' => UPDATE_VERIFY_FAILED,
            'message' => 'the new destination could not be verified after '
                . 'the create call; the old destination was NOT deleted. '
                . 'Inspect the domain before retrying.',
        ];
    }

    try {
        $deleteOld();
    } catch (Throwable $exception) {
        return [
            'status' => UPDATE_NEEDS_MANUAL_DELETE,
            'message' => 'NEEDS MANUAL DELETE (old destination): the new '
                . 'destination was created and verified, but deleting the '
                . 'old destination failed: ' . $exception->getMessage(),
        ];
    }

    return [
        'status' => UPDATE_UPDATED,
        'message' => 'updated',
    ];
}

/**
 * Print one forwarder payload as a JSON Lines row on stdout.
 *
 * Mirrors the degradation strategy of Cli\emitDomainLine() with a
 * forwarder-shaped fallback: when the full payload cannot be encoded,
 * the forwarders are dropped, an "encode" error is recorded, and the
 * domain/ok/packageId fields survive so the row never vanishes and its
 * ok state stays truthful.
 *
 * @param array<string,mixed> $payload
 * @return bool True when the full payload encoded cleanly.
 */
function emitForwarderLine(array $payload): bool
{
    return emitListLine(
        $payload,
        'forwarders',
        'forwarder data could not be JSON-encoded'
    );
}

/**
 * Print one per-domain payload carrying a list under $listKey as a JSON
 * Lines row on stdout, degrading instead of vanishing on an encode
 * failure: the list is dropped, an "encode" error is recorded, and the
 * domain/ok/packageId fields survive.
 *
 * @param array<string,mixed> $payload
 * @return bool True when the full payload encoded cleanly.
 */
function emitListLine(array $payload, string $listKey, string $encodeError): bool
{
    $encoded = json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($encoded !== false) {
        echo $encoded . "\n";

        return true;
    }

    $degraded = [
        'domain' => is_string($payload['domain'] ?? null) ? $payload['domain'] : null,
        'ok' => (bool) ($payload['ok'] ?? false),
        'packageId' => $payload['packageId'] ?? null,
        $listKey => [],
        'errors' => ['encode' => $encodeError],
    ];

    foreach ((array) ($payload['errors'] ?? []) as $key => $message) {
        $degraded['errors'][$key] = $message;
    }

    $encoded = json_encode($degraded, JSON_UNESCAPED_SLASHES);

    echo ($encoded === false ? '{"domain":null,"ok":false}' : $encoded) . "\n";

    return false;
}

/*
 * Mailbox helpers.
 *
 * LIVE-PROVEN 2026-12-29 (read-only listing plus one operator-run reset),
 * none of it documented in docs/20i.apib:
 *   GET  /package/{id}/email/{domain}/mailbox
 *        -> {"name":"<domain>","mailbox":[{"id":"m123","local":"info",
 *           "enabled":true,"lastPasswordChange":"...","quotaMB":..,
 *           "usageMB":..,...}]}
 *   POST /package/{id}/email/{domain}
 *        {"update":{"<mailboxId>":{"password":"<new>"}}}
 *        -> {"result":{"result":[],"name":"<domain>"}}
 * The reply says nothing about success, so a reset is verified by
 * re-listing: lastPasswordChange must change.
 */

const MAILBOX_PASSWORD_MIN_LENGTH = 12;
const MAILBOX_PASSWORD_MAX_LENGTH = 128;

/*
 * Generated-password alphabet, safe to paste from WhatsApp and to read
 * aloud: no 0 O 1 l I look-alikes, and none of * _ ~ ` (WhatsApp formatting
 * markers) or whitespace. At most one symbol, drawn from @ # % !.
 */
const PASSWORD_UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
const PASSWORD_LOWER = 'abcdefghijkmnopqrstuvwxyz';
const PASSWORD_DIGITS = '23456789';
const PASSWORD_SYMBOLS = '@#%!';

/**
 * Parse a mailbox address of the form local@domain.
 *
 * Same rules as forward subjects: lowercased, catch-all and wildcard
 * refused.
 *
 * @return array{local:string,domain:string}
 * @throws InvalidArgumentException When the spec is not a usable mailbox.
 */
function parseMailboxSpec(string $spec): array
{
    $separator = strrpos($spec, '@');
    $local = $separator === false ? '' : trim(substr($spec, 0, $separator));

    if ($separator !== false && (isCatchAllSubject($local) || isWildcardSubject($local))) {
        throw new InvalidArgumentException(
            "Refusing catch-all or wildcard mailbox '{$spec}': name one "
            . 'mailbox explicitly.'
        );
    }

    try {
        return parseForwardSpec($spec);
    } catch (InvalidArgumentException $exception) {
        throw new InvalidArgumentException(
            str_replace('forward spec', 'mailbox spec', $exception->getMessage())
        );
    }
}

/**
 * Reduce a mailbox listing response to the fields operators need.
 *
 * Entries without a string id or local part are dropped (they cannot be
 * addressed safely). A mailbox list keyed by ID is tolerated alongside a
 * plain list.
 *
 * @param array<mixed> $response Decoded GET .../mailbox reply.
 * @return array<int,array<string,mixed>>
 */
function extractMailboxes(array $response): array
{
    $entries = isset($response['mailbox']) && is_array($response['mailbox'])
        ? $response['mailbox']
        : [];
    $mailboxes = [];

    foreach ($entries as $entry) {
        if (
            !is_array($entry)
            || !isset($entry['id'], $entry['local'])
            || !is_string($entry['id'])
            || !is_string($entry['local'])
            || $entry['id'] === ''
            || $entry['local'] === ''
        ) {
            continue;
        }

        $mailboxes[] = [
            'id' => $entry['id'],
            'local' => $entry['local'],
            'enabled' => $entry['enabled'] ?? null,
            'lastPasswordChange' => $entry['lastPasswordChange'] ?? null,
            'quotaMB' => $entry['quotaMB'] ?? null,
            'usageMB' => $entry['usageMB'] ?? null,
            'receive' => $entry['receive'] ?? null,
            'send' => $entry['send'] ?? null,
            'serviceLevel' => $entry['serviceLevel'] ?? null,
        ];
    }

    return $mailboxes;
}

/**
 * Fetch the mailboxes of one domain on a package.
 *
 * @return array<int,array<string,mixed>>
 * @throws RuntimeException When the API swallows a 404 for the route.
 */
function listMailboxes(Services $servicesApi, string $packageId, string $domain): array
{
    $response = $servicesApi->getWithFields(
        '/package/' . rawurlencode($packageId)
            . '/email/' . rawurlencode($domain) . '/mailbox'
    );

    return extractMailboxes(assertApiResponse(
        $response,
        "mailboxes of {$domain} on package {$packageId}"
    ));
}

/**
 * Find a mailbox by local part, case-insensitively.
 *
 * @param array<int,array<string,mixed>> $mailboxes
 * @return array<string,mixed>|null
 */
function findMailbox(array $mailboxes, string $local): ?array
{
    foreach ($mailboxes as $mailbox) {
        if (sameAddress($mailbox['local'], $local)) {
            return $mailbox;
        }
    }

    return null;
}

/**
 * Refuse a password that is empty, too short, too long, or not printable
 * ASCII without spaces. The value is never echoed in the message.
 *
 * @throws InvalidArgumentException When the password is unusable.
 */
function assertUsableMailboxPassword(string $password): void
{
    $length = strlen($password);

    if ($length < MAILBOX_PASSWORD_MIN_LENGTH || $length > MAILBOX_PASSWORD_MAX_LENGTH) {
        throw new InvalidArgumentException(
            'A mailbox password must be ' . MAILBOX_PASSWORD_MIN_LENGTH
            . '-' . MAILBOX_PASSWORD_MAX_LENGTH . ' characters.'
        );
    }

    if (preg_match('/^[\x21-\x7E]+$/', $password) !== 1) {
        throw new InvalidArgumentException(
            'A mailbox password may contain printable ASCII only, '
            . 'with no spaces.'
        );
    }
}

/**
 * Generate a strong password that is safe to copy from WhatsApp.
 *
 * Letters and digits without look-alikes, at least two of each class,
 * plus exactly one of @ # % ! placed away from both ends (so trailing
 * punctuation is never trimmed when pasted). Uses random_int().
 *
 * @throws InvalidArgumentException When the length is out of range.
 */
function generateMailboxPassword(int $length = 20): string
{
    if ($length < MAILBOX_PASSWORD_MIN_LENGTH || $length > MAILBOX_PASSWORD_MAX_LENGTH) {
        throw new InvalidArgumentException('Unsupported password length.');
    }

    $pick = static function (string $alphabet): string {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    };

    $characters = [];

    foreach ([PASSWORD_UPPER, PASSWORD_LOWER, PASSWORD_DIGITS] as $alphabet) {
        $characters[] = $pick($alphabet);
        $characters[] = $pick($alphabet);
    }

    $all = PASSWORD_UPPER . PASSWORD_LOWER . PASSWORD_DIGITS;

    while (count($characters) < $length - 1) {
        $characters[] = $pick($all);
    }

    // Fisher-Yates with a CSPRNG; shuffle() is not cryptographically secure.
    for ($index = count($characters) - 1; $index > 0; $index--) {
        $swap = random_int(0, $index);
        [$characters[$index], $characters[$swap]] =
            [$characters[$swap], $characters[$index]];
    }

    array_splice(
        $characters,
        random_int(1, count($characters) - 1),
        0,
        [$pick(PASSWORD_SYMBOLS)]
    );

    return implode('', $characters);
}

/**
 * Build the payload that sets mailbox passwords, keyed by mailbox ID.
 *
 * @param array<string,string> $passwordsById
 * @return array<string,mixed>
 * @throws InvalidArgumentException When an ID or password is unusable.
 */
function buildMailboxPasswordPayload(array $passwordsById): array
{
    if ($passwordsById === []) {
        throw new InvalidArgumentException(
            'Refusing to build a password payload without mailboxes.'
        );
    }

    $update = [];

    foreach ($passwordsById as $id => $password) {
        $id = (string) $id;

        // An all-digit ID would become a PHP int key and could encode as a list.
        if ($id === '' || preg_match('/^(?!\d+$)\S+$/', $id) !== 1) {
            throw new InvalidArgumentException('Unusable mailbox ID in a password payload.');
        }

        assertUsableMailboxPassword((string) $password);
        $update[$id] = ['password' => (string) $password];
    }

    return ['update' => $update];
}

/**
 * Set one mailbox password. The caller must verify by re-listing.
 *
 * @throws RuntimeException When the API swallows a 404 for the route.
 *         The message never contains the password.
 */
function setMailboxPassword(
    Services $servicesApi,
    string $packageId,
    string $domain,
    string $mailboxId,
    string $password
): void {
    $response = $servicesApi->postWithFields(
        '/package/' . rawurlencode($packageId)
            . '/email/' . rawurlencode($domain),
        buildMailboxPasswordPayload([$mailboxId => $password])
    );

    if ($response === null) {
        throw new RuntimeException(
            "The 20i API returned no data resetting the password (a 404 on "
            . "the email route for '{$domain}' was swallowed by the REST "
            . 'client). The password was NOT changed.'
        );
    }
}

/**
 * Determine whether a mailbox's lastPasswordChange moved.
 *
 * The API's reply to a reset is empty of evidence, so this is the only
 * proof. Equal values, or no value on either side, are not proof.
 *
 * @param mixed $before lastPasswordChange before the reset.
 * @param mixed $after lastPasswordChange after the reset.
 */
function passwordChangeObserved($before, $after): bool
{
    if (!is_scalar($after) || (string) $after === '') {
        return false;
    }

    return !is_scalar($before) || (string) $before !== (string) $after;
}

/**
 * Re-list until the mailbox's lastPasswordChange differs from $before.
 *
 * @param callable():array<int,array<string,mixed>> $fetchMailboxes
 * @param mixed $before
 * @param (callable(int):void)|null $sleep Injected for tests.
 */
function verifyMailboxPasswordChanged(
    callable $fetchMailboxes,
    string $mailboxId,
    $before,
    int $attempts = 3,
    ?callable $sleep = null
): bool {
    $sleep = $sleep ?? static function (int $seconds): void {
        sleep($seconds);
    };

    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        foreach ($fetchMailboxes() as $mailbox) {
            if (
                $mailbox['id'] === $mailboxId
                && passwordChangeObserved($before, $mailbox['lastPasswordChange'])
            ) {
                return true;
            }
        }

        if ($attempt < $attempts) {
            $sleep(1);
        }
    }

    return false;
}

/**
 * Format one credential for output.
 *
 * Styles: "jsonl" (one JSON object per line) and "whatsapp" (the address
 * on one line, the password alone on the next, entries separated by a
 * blank line, no markdown, so it pastes cleanly into a chat).
 *
 * @throws InvalidArgumentException On an unknown style.
 */
function formatCredential(string $style, string $email, string $password, bool $first): string
{
    if ($style === 'whatsapp') {
        return ($first ? '' : "\n") . $email . "\n" . $password . "\n";
    }

    if ($style === 'jsonl') {
        $encoded = json_encode(
            ['email' => $email, 'password' => $password],
            JSON_UNESCAPED_SLASHES
        );

        if ($encoded === false) {
            throw new RuntimeException('Unable to encode a credential row.');
        }

        return $encoded . "\n";
    }

    throw new InvalidArgumentException("Unknown credential style '{$style}'.");
}

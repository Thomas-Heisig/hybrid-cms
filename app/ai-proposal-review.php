<?php
declare(strict_types=1);

namespace HybridCms\ProposalReview;

require_once __DIR__ . '/editorial-access.php';

use InvalidArgumentException;
use StarterStorage;

/** A single short-lived, private review per authenticated editor session. */
const SESSION_KEY = 'cms19_editorial_review';
const REVIEW_LIFETIME = 900;

final class ProposalReviewException extends InvalidArgumentException {}

/**
 * The hook is a trusted local site adapter, never a request parameter. It must
 * authenticate the delegated session and check its edit permission itself.
 */
function accessContext(StarterStorage $store, bool $owner): ?array
{
    if ($owner) {
        $version = $_SESSION['password_version'] ?? null;
        return is_string($version) && $version !== ''
            ? ['actor'=>'admin', 'credential'=>hash('sha256', "owner\0" . $version)]
            : null;
    }
    if (!function_exists('hybridCmsSiteProposalContext')) {
        return \HybridCms\EditorialAccess\proposalContext($store);
    }
    $context = \hybridCmsSiteProposalContext($store);
    if (!is_array($context)) {
        return null;
    }
    foreach (['account','credential_version','actor'] as $field) {
        $value = $context[$field] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > 180
            || trim($value) !== $value || preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]+\z/uD', $value) !== 1) {
            return null;
        }
    }
    return [
        'actor'=>$context['actor'],
        'credential'=>hash('sha256', "delegated\0" . $context['account'] . "\0" . $context['credential_version']),
    ];
}

function inputText(array $input, string $key, int $max, bool $required = true): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
        throw new ProposalReviewException('Ungültige Eingabe: ' . $key);
    }
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($required && $value === '') {
        throw new ProposalReviewException('Bitte alle Pflichtfelder ausfüllen.');
    }
    return $value;
}

/** Never treat a source reference as a command, filesystem path or URL to fetch. */
function proposalInput(array $input): array
{
    $fields = [
        'title' => 180, 'slug' => 100, 'type' => 16, 'excerpt' => 1000,
        'origin' => 300, 'kind' => 16, 'sources' => 12000, 'proposal' => 40000,
    ];
    $result = [];
    foreach ($fields as $key => $limit) {
        $result[$key] = inputText($input, $key, $limit, $key !== 'excerpt');
    }
    if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $result['slug'])) {
        throw new ProposalReviewException('Adressen bestehen aus Kleinbuchstaben, Zahlen und Bindestrichen.');
    }
    if (!in_array($result['type'], ['page','post','project'], true)) {
        throw new ProposalReviewException('Unbekannter Inhaltstyp.');
    }
    if (!in_array($result['kind'], ['editorial','ai'], true)
        || str_contains($result['origin'], "\n")) {
        throw new ProposalReviewException('Bitte die Herkunft des Vorschlags eindeutig angeben.');
    }
    return $result;
}

/** Construct only an ordinary unpublished classic draft, never accept caller supplied status or ID. */
function draft(array $proposal): array
{
    $data = proposalInput($proposal);
    $label = $data['kind'] === 'ai' ? 'KI-unterstützter Vorschlag' : 'Redaktioneller Vorschlag';
    $body = $data['proposal'] . "\n\n---\n\n"
        . $label . " · redaktionell zu prüfen\n"
        . 'Herkunft (Angabe der Redaktion): ' . $data['origin'] . "\n\n"
        . "Quellenhinweise (noch nicht automatisch überprüft):\n" . $data['sources'];
    if (strlen($body) > 65536) {
        throw new ProposalReviewException('Vorschlag und Quellen überschreiten das Textlimit.');
    }
    return [
        'title'=>$data['title'], 'slug'=>$data['slug'], 'type'=>$data['type'],
        'excerpt'=>$data['excerpt'], 'body'=>$body, 'body_format'=>'plain', 'status'=>'draft',
    ];
}

function stage(array $input, string $credential, int $now): array
{
    if ($credential === '') {
        throw new ProposalReviewException('Die Anmeldung ist nicht mehr gültig.');
    }
    $data = proposalInput($input);
    draft($data);
    return [
        'token'=>bin2hex(random_bytes(32)), 'expires'=>$now + REVIEW_LIFETIME,
        'credential'=>$credential, 'proposal'=>$data,
    ];
}

function currentReview(mixed $review, string $credential, int $now): ?array
{
    if (!is_array($review) || !is_string($review['token'] ?? null)
        || !is_string($review['credential'] ?? null) || $credential === ''
        || !hash_equals($credential, $review['credential'])
        || !is_int($review['expires'] ?? null) || $review['expires'] <= $now
        || !is_array($review['proposal'] ?? null)) {
        return null;
    }
    return $review;
}

/** The accepted bytes are those displayed in the review, not fields submitted with Accept. */
function confirmedDraft(array $review, mixed $token, mixed $confirmed): array
{
    if (!is_string($token) || !hash_equals($review['token'], $token) || $confirmed !== '1') {
        throw new ProposalReviewException('Bitte den aktuellen Vorschlag ausdrücklich in einen neuen Entwurf übernehmen.');
    }
    return draft($review['proposal']);
}

function accept(StarterStorage $store, array $review, mixed $token, mixed $confirmed, string $actor): int
{
    $input = confirmedDraft($review,$token,$confirmed);
    // Native address conflict detection and history are used. No existing content is modified.
    return $store->save(0, 1, $input, $actor);
}

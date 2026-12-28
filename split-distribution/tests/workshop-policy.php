<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-workshop-inbox.php';

function checkWorkshop(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$old = splitWorkshopSubmissionPolicy([], 'unknown', 0);
checkWorkshop($old['credit_preference'] === 'undecided'
    && $old['credit_name'] === '' && $old['publication_permission'] === false, 'Legacy submissions cannot grant permission.');
$named = splitWorkshopSubmissionPolicy(['credit_preference' => 'named', 'credit_name' => 'M. Müller',
    'publication_permission' => '1'], 'own', 1);
checkWorkshop($named['credit_name'] === 'M. Müller' && $named['publication_permission'] === true
    && $named['accepted_at'] === '1970-01-01T00:00:01Z', 'Named permission not recorded.');
$anonymous = splitWorkshopSubmissionPolicy(['credit_preference' => 'anonymous', 'credit_name' => 'Private Name',
    'publication_permission' => '1'], 'licensed', 1);
checkWorkshop($anonymous['credit_name'] === '' && $anonymous['publication_permission'] === true,
    'Anonymous attribution exposed private name.');
foreach ([
    [['credit_preference' => 'anonymous', 'publication_permission' => '1'], 'unknown'],
    [['credit_preference' => 'undecided', 'publication_permission' => '1'], 'own'],
    [['credit_preference' => 'named', 'publication_permission' => '1'], 'own'],
    [['credit_preference' => ['anonymous']], 'own'],
] as [$input, $rights]) {
    try {
        splitWorkshopSubmissionPolicy($input, $rights, 1);
        throw new RuntimeException('Invalid permission accepted.');
    } catch (InvalidArgumentException $expected) {
        // Expected.
    }
}
$links = splitWorkshopRouteLinks(['location' => 'Ring 14', 'source' => 'https://example.test/denkmal'], '27777 Ganderkesee');
checkWorkshop($links['map'] === 'https://www.openstreetmap.org/search?query=Ring%2014%2C%2027777%20Ganderkesee'
    && str_ends_with($links['route'], 'Ring%2014%2C%2027777%20Ganderkesee'), 'Route location not encoded.');
checkWorkshop($links['directions'] && $links['apple'] === 'https://maps.apple.com/?daddr=Ring%2014%2C%2027777%20Ganderkesee'
    && $links['google'] === 'https://www.google.com/maps/dir/?api=1&destination=Ring%2014%2C%2027777%20Ganderkesee', 'Native map handoff incorrect.');
$search = splitWorkshopRouteLinks(['title' => 'Historisches Objekt', 'location' => 'Ring', 'source' => 'https://example.test'], '27777 Ganderkesee');
checkWorkshop(!$search['directions'] && str_contains($search['apple'], '?q=') && str_contains($search['google'], '/search/?api=1&query='), 'Vague address must remain search.');
$withoutSource = splitWorkshopRouteLinks(['location' => 'Ring 14'], '27777 Ganderkesee');
checkWorkshop(!$withoutSource['directions'], 'Unsourced address must remain search.');
$coordinates = ['location' => 'Ring', 'source' => 'https://example.test', 'latitude' => 53.04, 'longitude' => 8.57];
checkWorkshop(!splitWorkshopRouteLinks($coordinates, '27777 Ganderkesee')['directions'], 'Unverified GPS used as target.');
$coordinates['route_coordinates_verified'] = true;
$point = splitWorkshopRouteLinks($coordinates, '27777 Ganderkesee');
checkWorkshop($point['directions'] && str_contains($point['apple'], '53.0400000%2C8.5700000'), 'Verified point not used.');
$coordinates['latitude'] = 999;
checkWorkshop(!splitWorkshopRouteLinks($coordinates, '27777 Ganderkesee')['directions'], 'Invalid GPS used as target.');
checkWorkshop(splitWorkshopRouteLinks(['location' => ''], '27777 Ganderkesee') === [], 'Missing location invented.');
$targetA = str_repeat('a', 32);
$targetB = str_repeat('b', 32);
$catalogTask = ['id' => 'example', 'related_content_id' => $targetA];
$emptyState = ['links' => []];
$explicitState = ['links' => ['example' => $targetB]];
checkWorkshop(splitWorkshopTargetId($catalogTask, $emptyState) === $targetA, 'Catalog target not offered.');
checkWorkshop(splitWorkshopTargetId($catalogTask, $explicitState) === $targetB, 'Explicit target not preferred.');
checkWorkshop(splitWorkshopPublishedTarget($catalogTask, $emptyState, static fn() => []) === null,
    'Unpublished or unlisted target exposed.');
checkWorkshop(splitWorkshopPublishedTarget($catalogTask, $explicitState, static fn(string $id) => [
    ['content_id' => $id, 'slug' => 'target', 'title' => 'Example']
]) === ['content_id' => $targetB, 'slug' => 'target', 'title' => 'Example'], 'Published target missing.');
checkWorkshop(splitWorkshopPublishedTarget($catalogTask, $emptyState, static fn() => [
    ['content_id' => $targetB, 'slug' => 'wrong', 'title' => 'Other']
]) === null, 'Mismatched identity exposed.');
echo "Workshop policy, route and publication target tests passed.\n";

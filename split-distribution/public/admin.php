<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-history.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-list.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-plugins.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-overview.php';

if (($_GET['tab'] ?? null) === 'recherche') {
    require dirname(__DIR__) . '/core/app/split-research-view.php';
    exit;
}

try {
    $site = splitSiteInstance();
    startSession();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    $cms = splitCmsDatabase();
    $database = splitContentDatabase();
    $contentRoles = splitContentRoles($database, $site['site_id']);
    require_once dirname(__DIR__) . '/core/app/split-media-picker.php';
    $availableTopics = splitAvailableTopics($database, $site['site_id']);
    $message = '';
    $error = '';
    $mediaBrowse = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        // A browse POST carries current form values but never enters persistence actions.
        $mediaBrowse = array_key_exists('media_browse', $_POST)
            && in_array($action, ['save-draft', 'create-draft'], true);
        if ($mediaBrowse) {
            try {
                splitMediaPickerInput($_POST);
                $message = 'Medienauswahl aktualisiert. Der Entwurf wurde nicht gespeichert.';
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }
        } else {
        try {
            if ($action === 'create-user') {
                if ($user['role_key'] !== 'admin') {
                    throw new InvalidArgumentException('Nur Admins dürfen Benutzer anlegen.');
                }
                $loginName = splitText($_POST, 'login_name', 64);
                $displayName = splitText($_POST, 'display_name', 120);
                $email = splitText($_POST, 'email', 254);
                $roleKey = splitText($_POST, 'role_key', 16);
                $password = $_POST['password'] ?? null;
                if (!is_string($password)) {
                    throw new InvalidArgumentException('Ein Kennwort mit mindestens 16 Zeichen und höchstens 72 Bytes ist erforderlich.');
                }
                splitCreateUser($loginName, $displayName, $email, $password, $roleKey, $user['user_id']);
                redirect('admin.php?user=created#benutzer');
            }
            if ($action === 'set-user-access') {
                if ($user['role_key'] !== 'admin') {
                    throw new InvalidArgumentException('Nur Admins dürfen Benutzer ändern.');
                }
                $targetUserId = $_POST['user_id'] ?? null;
                $roleKey = splitText($_POST, 'role_key', 16);
                $status = $_POST['status'] ?? null;
                if (!is_string($targetUserId) || !is_string($status) || !in_array($status, ['active', 'disabled'], true)) {
                    throw new InvalidArgumentException('Benutzerkennung oder Status ist ungültig.');
                }
                splitSetUserAccess($targetUserId, $roleKey, $status === 'active', $user['user_id']);
                redirect('admin.php?user=updated#benutzer');
            }
            if ($action === 'reset-user-password') {
                if ($user['role_key'] !== 'admin') {
                    throw new InvalidArgumentException('Nur Admins dürfen Kennwörter zurücksetzen.');
                }
                $targetUserId = $_POST['user_id'] ?? null;
                $password = $_POST['password'] ?? null;
                $confirmation = $_POST['password_confirm'] ?? null;
                if (!is_string($targetUserId) || !is_string($password) || !is_string($confirmation)
                    || $password !== $confirmation) {
                    throw new InvalidArgumentException('Kennwort oder Wiederholung ist ungültig.');
                }
                splitResetUserPassword($targetUserId, $password, $user['user_id']);
                if ($targetUserId === $user['user_id']) {
                    endSession();
                    redirect('login.php?password=changed');
                }
                redirect('admin.php?user=password-reset#benutzer');
            }
            if ($action === 'save-field-definition') {
                if ($user['role_key'] !== 'admin') {
                    throw new InvalidArgumentException('Nur Admins dürfen Felddefinitionen verwalten.');
                }
                $roleKey = splitText($_POST, 'role_key', 64);
                $fieldKey = splitText($_POST, 'field_key', 64);
                $valueType = splitText($_POST, 'value_type', 16);
                $label = splitText($_POST, 'label', 240);
                $completenessPolicy = splitText($_POST, 'completeness_policy', 16);
                $validationRules = null;
                if (($_POST['update_validation'] ?? null) === '1') {
                    $validationRules = [];
                    foreach (['min_length', 'max_length'] as $rule) {
                        $value = $_POST[$rule] ?? '';
                        if (!is_string($value) || ($value !== ''
                            && preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/D', $value) !== 1)) {
                            throw new InvalidArgumentException('Die Textlänge muss eine ganze Zahl zwischen 0 und 20000 sein.');
                        }
                        if ($value !== '') {
                            $validationRules[$rule] = (int) $value;
                        }
                    }
                    foreach (['min_date', 'max_date'] as $rule) {
                        $value = $_POST[$rule] ?? '';
                        if (!is_string($value)) {
                            throw new InvalidArgumentException('Die Datumsgrenze ist ungültig.');
                        }
                        if ($value !== '') {
                            $validationRules[$rule] = $value;
                        }
                    }
                }
                splitUpsertContentFieldDefinition(
                    $database,
                    $site['site_id'],
                    $roleKey,
                    $fieldKey,
                    $valueType,
                    $label,
                    ($_POST['public_visible'] ?? null) === '1',
                    ($_POST['sensitive'] ?? null) === '1',
                    $completenessPolicy,
                    $validationRules
                );
                splitRecordAudit(
                    $cms,
                    $site['site_id'],
                    $user['user_id'],
                    'content_field_definition_saved',
                    'content_field_definition',
                    $roleKey . '.' . $fieldKey,
                    ['value_type' => $valueType, 'validation_rules_changed' => $validationRules !== null,
                        'validation_rules' => $validationRules],
                    gmdate('Y-m-d\TH:i:s\Z')
                );
                redirect('admin.php?field=updated#felddefinitionen');
            }
            if ($action === 'add-relation') {
                $fromContentId = $_POST['content_id'] ?? null;
                $toContentId = $_POST['target_content_id'] ?? null;
                $sortOrder = filter_var(
                    $_POST['sort_order'] ?? '0',
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => -100000, 'max_range' => 100000]]
                );
                if (!is_string($fromContentId) || !is_string($toContentId) || $sortOrder === false) {
                    throw new InvalidArgumentException('Quellinhalt, Zielinhalt oder Reihenfolge ist ungültig.');
                }
                $relationType = splitText($_POST, 'relation_type', 64);
                $label = splitText($_POST, 'label', 240);
                $relationId = splitAddContentRelation(
                    $database,
                    $site['site_id'],
                    $fromContentId,
                    $toContentId,
                    $relationType,
                    $sortOrder,
                    $label
                );
                splitRecordAudit(
                    $cms,
                    $site['site_id'],
                    $user['user_id'],
                    'content.relation_added',
                    'content_relation',
                    $relationId,
                    ['from' => $fromContentId, 'to' => $toContentId, 'type' => $relationType],
                    gmdate('Y-m-d\TH:i:s\Z')
                );
                redirect('admin.php?bearbeiten=' . rawurlencode($fromContentId) . '&relation=added#relations');
            }
            if ($action === 'remove-translation') {
                $contentId = $_POST['content_id'] ?? null;
                $relationId = $_POST['relation_id'] ?? null;
                if (!is_string($contentId) || !is_string($relationId)) {
                    throw new InvalidArgumentException('Inhalts- oder Beziehungskennung ist ungültig.');
                }
                splitRemoveTranslationRelation($database, $site['site_id'], $contentId, $relationId, $user['user_id']);
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&relation=removed#relations');
            }
            if ($action === 'add-evidence') {
                $contentId = $_POST['content_id'] ?? null;
                $sourceContentId = $_POST['source_content_id'] ?? null;
                if (!is_string($contentId) || !is_string($sourceContentId)) {
                    throw new InvalidArgumentException('Inhalt oder Quelle ist ungültig.');
                }
                $blockId = splitText($_POST, 'block_id', 128);
                $relationType = splitText($_POST, 'relation_type', 64);
                $locator = splitText($_POST, 'locator', 500);
                $evidenceId = splitAddEvidenceLink(
                    $database,
                    $site['site_id'],
                    $contentId,
                    $sourceContentId,
                    $blockId === '' ? null : $blockId,
                    $relationType,
                    $locator
                );
                splitRecordAudit(
                    $cms,
                    $site['site_id'],
                    $user['user_id'],
                    'content.evidence_added',
                    'evidence_link',
                    $evidenceId,
                    ['content_id' => $contentId, 'source_content_id' => $sourceContentId],
                    gmdate('Y-m-d\TH:i:s\Z')
                );
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&evidence=added#evidence');
            }
            if ($action === 'review-evidence') {
                if ($user['role_key'] !== 'admin') {
                    throw new InvalidArgumentException('Nur Admins dürfen Quellenbezüge prüfen.');
                }
                $evidenceId = $_POST['evidence_id'] ?? null;
                $status = $_POST['review_status'] ?? null;
                if (!is_string($evidenceId) || !is_string($status)) {
                    throw new InvalidArgumentException('Quellenbezug oder Prüfstatus ist ungültig.');
                }
                splitReviewEvidenceLink($database, $site['site_id'], $evidenceId, $status, $user['user_id']);
                splitRecordAudit(
                    $cms,
                    $site['site_id'],
                    $user['user_id'],
                    'content.evidence_reviewed',
                    'evidence_link',
                    $evidenceId,
                    ['review_status' => $status],
                    gmdate('Y-m-d\TH:i:s\Z')
                );
                redirect('admin.php?evidence=reviewed');
            }
            if ($action === 'create-draft') {
                $title = splitText($_POST, 'title', 180);
                $slug = splitText($_POST, 'slug', 100);
                $summary = splitText($_POST, 'summary', 500);
                $body = splitText($_POST, 'body', 200000);
                $roleKey = splitText($_POST, 'role_key', 64);
                if (!in_array($roleKey, $contentRoles, true)) {
                    throw new InvalidArgumentException('Der Inhaltstyp ist nicht verfügbar.');
                }
                $fieldValues = $_POST['fields'] ?? [];
                if (!is_array($fieldValues)) {
                    throw new InvalidArgumentException('Die strukturierten Feldwerte sind ungültig.');
                }
                $mediaIds = $_POST['media_ids'] ?? [];
                if (!is_array($mediaIds)) {
                    throw new InvalidArgumentException('Die Medienauswahl ist ungültig.');
                }
                $topicIds = isset($_POST['topics_present']) ? ($_POST['topic_ids'] ?? []) : null;
                if ($topicIds !== null && !is_array($topicIds)) {
                    throw new InvalidArgumentException('Die Themenauswahl ist ungültig.');
                }
                if ($user['role_key'] !== 'admin') {
                    foreach (splitContentFieldDefinitions($database, $site['site_id'], $roleKey) as $definition) {
                        if ($definition['sensitive']) {
                            unset($fieldValues[$definition['field_key']]);
                        }
                    }
                }
                if ($slug === '') {
                    $slug = splitSlug($title);
                }
                $childInput=$_POST['child_article']??null;
                if($childInput!==null&&!is_array($childInput))throw new InvalidArgumentException('Ungültige Kindartikel-Auswahl.');
                $createdId=splitCreateDraft(
                    $title,
                    $slug,
                    $summary,
                    $body,
                    $user['user_id'],
                    $roleKey,
                    $fieldValues,
                    $mediaIds,
                    array_key_exists('event_date', $_POST) ? splitText($_POST, 'event_date', 32) : null,
                    $topicIds,
                    array_key_exists('body_format', $_POST) ? splitText($_POST, 'body_format', 10) : 'plain',
                    array_key_exists('cover_media_id', $_POST) ? splitText($_POST, 'cover_media_id', 32) : null,
                    $childInput
                );
                if($childInput!==null&&splitChildArticleInput($childInput)!==null)redirect('admin.php?bearbeiten='.rawurlencode($createdId).'&child=changed#child-article');
                redirect('admin.php?saved=1');
            }
            if ($action === 'change-type') {
                $contentId = $_POST['content_id'] ?? null;
                $versionNo = filter_var($_POST['version_no'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $newType = splitText($_POST, 'role_key', 64);
                if (!is_string($contentId) || $versionNo === false) {
                    throw new InvalidArgumentException('Der Inhaltsbezeichner oder die Fassung ist ungültig.');
                }
                splitChangeContentType($contentId, (int) $versionNo, $newType, $user['user_id']);
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&type=changed#editor');
            }
            if ($action === 'change-language') {
                $contentId = $_POST['content_id'] ?? null;
                $versionNo = filter_var($_POST['version_no'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $language = splitText($_POST, 'language', 5);
                if (!is_string($contentId) || $versionNo === false) {
                    throw new InvalidArgumentException('Der Inhaltsbezeichner oder die Fassung ist ungültig.');
                }
                splitChangeDraftLanguage($contentId, (int) $versionNo, $language, $user['user_id']);
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&language=changed#editor');
            }
            if ($action === 'save-compatibility-sections') {
                require_once dirname(__DIR__).'/core/app/split-compatibility-presentation.php';
                $contentId=$_POST['content_id']??null;$version=filter_var($_POST['version_no']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$input=$_POST['sections']??null;
                if(!is_string($contentId)||$version===false||!is_array($input))throw new InvalidArgumentException('Abschnittsangaben fehlen.');
                $input['order']??=[];
                splitSaveCompatibilitySectionsDraft($contentId,(int)$version,$input,$user['user_id']);
                redirect('admin.php?bearbeiten='.rawurlencode($contentId).'&sections=changed#compatibility-sections');
            }
            if ($action === 'save-child-article') {
                $contentId=$_POST['content_id']??null;
                $versionNo=filter_var($_POST['version_no']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!is_string($contentId)||$versionNo===false)throw new InvalidArgumentException('Inhaltskennung oder Fassung ungültig.');
                splitSaveChildArticleDraft($contentId,(int)$versionNo,$_POST['child_article']??null,$user['user_id']);
                redirect('admin.php?bearbeiten='.rawurlencode($contentId).'&child=changed#child-article');
            }
            if ($action === 'save-page-layout') {
                $contentId = $_POST['content_id'] ?? null;
                $versionNo = filter_var($_POST['version_no'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $layoutInput = $_POST['layout'] ?? null;
                if (!is_string($contentId) || $versionNo === false || !is_array($layoutInput)) {
                    throw new InvalidArgumentException('Inhaltskennung, Fassung oder Darstellung ist ungültig.');
                }
                splitSaveContentLayoutDraft($contentId, (int) $versionNo, $layoutInput, $user['user_id']);
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&layout=changed#page-layout');
            }
            if ($action === 'save-draft') {
                $contentId = $_POST['content_id'] ?? null;
                $versionNo = filter_var(
                    $_POST['version_no'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if (!is_string($contentId) || $versionNo === false) {
                    throw new InvalidArgumentException('Der Inhaltsbezeichner oder die Fassung ist ungültig.');
                }
                $title = splitText($_POST, 'title', 180);
                $slug = splitText($_POST, 'slug', 100);
                $summary = splitText($_POST, 'summary', 500);
                $body = splitText($_POST, 'body', 200000);
                $fieldValues = $_POST['fields'] ?? [];
                if (!is_array($fieldValues)) {
                    throw new InvalidArgumentException('Die strukturierten Feldwerte sind ungültig.');
                }
                $mediaIds = $_POST['media_ids'] ?? [];
                if (!is_array($mediaIds)) {
                    throw new InvalidArgumentException('Die Medienauswahl ist ungültig.');
                }
                $topicIds = isset($_POST['topics_present']) ? ($_POST['topic_ids'] ?? []) : null;
                if ($topicIds !== null && !is_array($topicIds)) {
                    throw new InvalidArgumentException('Die Themenauswahl ist ungültig.');
                }
                if ($user['role_key'] !== 'admin') {
                    $current = $database->prepare(
                        'SELECT role_key FROM content_versions WHERE site_id = :site_id AND content_id = :content_id '
                        . 'ORDER BY version_no DESC LIMIT 1'
                    );
                    $current->execute(['site_id' => $site['site_id'], 'content_id' => $contentId]);
                    $currentRole = $current->fetchColumn();
                    if (is_string($currentRole)) {
                        foreach (splitContentFieldDefinitions($database, $site['site_id'], $currentRole) as $definition) {
                            if ($definition['sensitive']) {
                                unset($fieldValues[$definition['field_key']]);
                            }
                        }
                    }
                }
                if ($slug === '') {
                    $slug = splitSlug($title);
                }
                $coverMediaId = array_key_exists('cover_media_id', $_POST)
                    ? splitText($_POST, 'cover_media_id', 32) : null;
                splitUpdateDraft(
                    $contentId,
                    (int) $versionNo,
                    $title,
                    $slug,
                    $summary,
                    $body,
                    $user['user_id'],
                    $fieldValues,
                    $mediaIds,
                    ($_POST['resolve_legacy_merge'] ?? null) === '1',
                    array_key_exists('event_date', $_POST) ? splitText($_POST, 'event_date', 32) : null,
                    $topicIds,
                    array_key_exists('body_format', $_POST) ? splitText($_POST, 'body_format', 10) : null,
                    $coverMediaId === '__keep' ? null : $coverMediaId
                );
                redirect('admin.php?saved=1');
            }
            if ($action === 'restore-version') {
                $contentId = $_POST['content_id'] ?? null;
                $sourceVersionId = $_POST['source_version_id'] ?? null;
                $versionNo = filter_var(
                    $_POST['version_no'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if (!is_string($contentId) || !is_string($sourceVersionId) || $versionNo === false) {
                    throw new InvalidArgumentException('Inhalts- oder Fassungskennung ist ungültig.');
                }
                splitRestoreVersionAsDraft($contentId, $sourceVersionId, (int) $versionNo, $user['user_id']);
                redirect('admin.php?versionen=' . rawurlencode($contentId) . '&restored=1');
            }
            if ($action === 'publish' || $action === 'schedule') {
                $contentId = $_POST['content_id'] ?? null;
                $versionNo = filter_var(
                    $_POST['version_no'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if (!is_string($contentId) || $versionNo === false) {
                    throw new InvalidArgumentException('Der Inhaltsbezeichner oder die Fassung ist ungültig.');
                }
                if ($action === 'schedule') {
                    $value = $_POST['scheduled_at'] ?? null;
                    $date = is_string($value)
                        ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('UTC'))
                        : false;
                    if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
                        throw new InvalidArgumentException('Der Veröffentlichungstermin in UTC ist ungültig.');
                    }
                    splitPublishDraft($contentId, $user['user_id'], (int) $versionNo,
                        $date->format('Y-m-d\TH:i:s\Z'));
                    redirect('admin-calendar.php?monat=' . $date->setTimezone(
                        new DateTimeZone(date_default_timezone_get())
                    )->format('Y-m') . '&scheduled=1');
                }
                splitPublishDraft($contentId, $user['user_id'], (int) $versionNo);
                redirect('admin.php?published=1');
            }
            throw new InvalidArgumentException('Die angeforderte Aktion ist unbekannt.');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        header('Allow: GET, POST');
    }

    $editing = null;
    $legacyDrafts = [];
    $editNotFound = false;
    if (array_key_exists('bearbeiten', $_GET)) {
        $editingId = $_GET['bearbeiten'];
        if (!is_string($editingId) || preg_match('/\A[a-f0-9]{32}\z/D', $editingId) !== 1) {
            $editNotFound = true;
            http_response_code(404);
        } else {
            $editQuery = $database->prepare(
                'SELECT v.content_id, v.version_id, v.version_no, v.role_key, v.title, v.slug, v.summary, '
                . 'v.language, v.body_format, v.body_json, v.metadata_json, v.lifecycle, v.created_at '
                . 'FROM content_versions v JOIN content_items i '
                . 'ON i.site_id = v.site_id AND i.content_id = v.content_id '
                . 'WHERE v.site_id = :site_id AND v.content_id = :content_id AND i.deleted_at IS NULL '
                . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
                . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) LIMIT 1'
            );
            $editQuery->execute(['site_id' => $site['site_id'], 'content_id' => $editingId]);
            $editing = $editQuery->fetch();
            if (!is_array($editing) || !in_array($editing['lifecycle'], ['draft', 'published'], true)) {
                $editing = null;
                $editNotFound = true;
                http_response_code(404);
            } else {
                try {
                    $editing['editable_body'] = splitEditableBody($editing['body_json']);
                    $editing['body_error'] = '';
                } catch (InvalidArgumentException $exception) {
                    $editing['editable_body'] = null;
                    $editing['body_error'] = $exception->getMessage();
                }
                $editing['field_definitions'] = splitContentFieldDefinitions(
                    $database,
                    $site['site_id'],
                    $editing['role_key']
                );
                $editing['field_values'] = splitContentFieldValues(
                    $database,
                    $site['site_id'],
                    $editing['version_id']
                );
                $editing['media_usages'] = splitContentMediaUsages(
                    $database,
                    $site['site_id'],
                    $editing['version_id']
                );
                $scheduledQuery = $database->prepare(
                    'SELECT scheduled_at FROM content_publications WHERE site_id = :site AND content_id = :content '
                    . 'AND version_id = :version AND published_at IS NULL AND scheduled_at > :now'
                );
                $scheduledQuery->execute(['site' => $site['site_id'], 'content' => $editing['content_id'],
                    'version' => $editing['version_id'], 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
                $editing['scheduled_at'] = $scheduledQuery->fetchColumn();
                $editing['relations'] = splitContentRelations(
                    $database,
                    $site['site_id'],
                    $editing['content_id']
                );
                $editing['translations'] = splitTranslationRelations($database, $site['site_id'], $editing['content_id']);
                $editing['translation_targets'] = splitTranslationRelationTargets(
                    $database,
                    $site['site_id'],
                    $editing['content_id']
                );
                $editing['evidence_links'] = splitEvidenceLinks(
                    $database,
                    $site['site_id'],
                    $editing['content_id']
                );
                $editing['relation_targets'] = splitContentRelationTargets(
                    $database,
                    $site['site_id'],
                    $editing['content_id']
                );
                $editing['topic_ids'] = splitContentTopicIds(
                    $database, $site['site_id'], $editing['content_id'], $editing['metadata_json']
                );
                $editing['type_metadata'] = json_decode($editing['metadata_json'], false, 64, JSON_THROW_ON_ERROR);
                if (!$editing['type_metadata'] instanceof stdClass
                    || (isset($editing['type_metadata']->chronology_event_date)
                        && !is_string($editing['type_metadata']->chronology_event_date))) {
                    throw new SplitRuntimeException('Die Inhaltsmetadaten sind ungültig.');
                }
                $legacyQuery = $database->prepare(
                    'SELECT d.snapshot_json, d.resolution_status, v.summary AS base_summary '
                    . 'FROM content_working_drafts d LEFT JOIN content_versions v '
                    . 'ON v.site_id = d.site_id AND v.version_id = d.base_version_id '
                    . 'WHERE d.site_id = :site AND d.content_id = :content '
                    . "AND d.resolution_status IN ('recovered', 'merge-review', 'merge-resolved') "
                    . 'ORDER BY d.updated_at DESC, d.draft_id'
                );
                $legacyQuery->execute(['site' => $site['site_id'], 'content' => $editing['content_id']]);
                $legacyDrafts = $legacyQuery->fetchAll();
            }
        }
    }
    $historyContentId = null;
    $historyVersions = [];
    $historyNotFound = false;
    $comparison = null;
    $comparisonError = '';
    if (array_key_exists('versionen', $_GET)) {
        $requestedHistoryId = $_GET['versionen'];
        if (!is_string($requestedHistoryId) || preg_match('/\A[a-f0-9]{32}\z/D', $requestedHistoryId) !== 1) {
            $historyNotFound = true;
            http_response_code(404);
        } else {
            $historyQuery = $database->prepare(
                'SELECT v.version_id, v.version_no, v.title, v.slug, v.language, v.lifecycle, v.created_at, v.created_by, v.metadata_json '
                . 'FROM content_versions v JOIN content_items i '
                . 'ON i.site_id = v.site_id AND i.content_id = v.content_id '
                . 'WHERE v.site_id = :site_id AND v.content_id = :content_id AND i.deleted_at IS NULL '
                . 'ORDER BY v.version_no DESC'
            );
            $historyQuery->execute(['site_id' => $site['site_id'], 'content_id' => $requestedHistoryId]);
            $historyVersions = $historyQuery->fetchAll();
            if ($historyVersions === []) {
                $historyNotFound = true;
                http_response_code(404);
            } else {
                $historyContentId = $requestedHistoryId;
                if (array_key_exists('version_a', $_GET) || array_key_exists('version_b', $_GET)) {
                    $beforeId = $_GET['version_a'] ?? null;
                    $afterId = $_GET['version_b'] ?? null;
                    if (!is_string($beforeId) || !is_string($afterId)) {
                        $comparisonError = 'Bitte zwei gültige Fassungen auswählen.';
                        http_response_code(400);
                    } else {
                        try {
                            $comparison = splitCompareContentVersions(
                                $database, $site['site_id'], $historyContentId, $beforeId, $afterId,
                                $user['role_key'] === 'admin'
                            );
                        } catch (InvalidArgumentException $exception) {
                            $comparisonError = $exception->getMessage();
                            http_response_code(400);
                        }
                    }
                }
            }
        }
    }

    if (($_GET['saved'] ?? null) === '1') {
        $message = 'Entwurf gespeichert.';
    } elseif (($_GET['published'] ?? null) === '1') {
        $message = 'Inhalt veröffentlicht.';
    } elseif (($_GET['user'] ?? null) === 'created') {
        $message = 'Benutzerkonto angelegt.';
    } elseif (($_GET['user'] ?? null) === 'updated') {
        $message = 'Benutzerzugriff aktualisiert.';
    } elseif (($_GET['user'] ?? null) === 'password-reset') {
        $message = 'Kennwort zurückgesetzt. Bestehende Sitzungen des Kontos sind ungültig.';
    } elseif (($_GET['field'] ?? null) === 'updated') {
        $message = 'Felddefinition gespeichert.';
    } elseif (($_GET['relation'] ?? null) === 'added') {
        $message = 'Inhaltsbeziehung gespeichert.';
    } elseif (($_GET['relation'] ?? null) === 'removed') {
        $message = 'Übersetzungsbeziehung entfernt.';
    } elseif (($_GET['evidence'] ?? null) === 'added') {
        $message = 'Quellenbezug gespeichert und zur Prüfung markiert.';
    } elseif (($_GET['evidence'] ?? null) === 'reviewed') {
        $message = 'Quellenbezug geprüft.';
    } elseif (($_GET['restored'] ?? null) === '1') {
        $message = 'Ältere Fassung als neuer Entwurf wiederhergestellt.';
    } elseif (($_GET['type'] ?? null) === 'changed') {
        $message = 'Inhaltstyp als neue Entwurfsfassung gespeichert.';
    } elseif (($_GET['language'] ?? null) === 'changed') {
        $message = 'Sprache als neue Entwurfsfassung gespeichert.';
    }
    $search = $_GET['suche'] ?? '';
    $pageValue = $_GET['seite'] ?? '1';
    $roleFilter = $_GET['typ'] ?? '';
    if (!is_string($search) || !is_string($pageValue) || !is_string($roleFilter)
        || preg_match('/\A[1-9][0-9]{0,5}\z/D', $pageValue) !== 1) {
        http_response_code(400);
        exit('Suche oder Seitennummer ist ungültig.');
    }
    try {
        $listing = splitListContent($database, $site['site_id'], $search, (int) $pageValue, $roleFilter);
    } catch (InvalidArgumentException $exception) {
        http_response_code(400);
        exit(h($exception->getMessage()));
    }
    $items = $listing['items'];
    $coverUrls = splitOverviewCoverUrls($database, $site, array_merge($items, $historyVersions));
    $themePlaceholder = splitOverviewThemePlaceholder($database, $site);
    $mergeReviewQuery = $database->prepare(
        'SELECT d.content_id, v.title FROM content_working_drafts d '
        . 'JOIN content_items i ON i.site_id = d.site_id AND i.content_id = d.content_id '
        . 'JOIN content_versions v ON v.site_id = d.site_id AND v.content_id = d.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = d.site_id AND v2.content_id = d.content_id) '
        . "WHERE d.site_id = :site AND d.resolution_status = 'merge-review' AND i.deleted_at IS NULL "
        . 'ORDER BY v.title, d.content_id'
    );
    $mergeReviewQuery->execute(['site' => $site['site_id']]);
    $mergeReviews = $mergeReviewQuery->fetchAll();
    $pluginWarning = '';
    try {
        $pluginLinks = splitPluginAdminLinks(splitActivePlugins(true));
    } catch (SplitRuntimeException | JsonException $exception) {
        error_log('Plugin navigation unavailable: ' . $exception->getMessage());
        $pluginLinks = [];
        $pluginWarning = 'Die Plugin-Konfiguration ist fehlerhaft; bitte die Pluginverwaltung prüfen.';
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Inhalte · Editor & Fassungen', true);
    echo '<header class="editor-page-header"><div><h1>Inhalte · Editor &amp; Fassungen</h1>'
        . '<p>Inhalte, Fassungen und ihre Bearbeitungsstände verwalten.</p></div>'
        . '<a class="cms-secondary-action" href="admin-content.php">Zur Inhaltsliste</a></header>'
        . '<section class="editor-overview" aria-label="Editorübersicht">'
        . '<article><span>Gefundene Inhalte</span><strong>' . $listing['total'] . '</strong></article>'
        . '<article><span>Aktuelle Seite</span><strong>' . $listing['page'] . ' / ' . $listing['pages'] . '</strong></article>'
        . '<article><span>Einträge auf dieser Seite</span><strong>' . count($items) . ' / ' . SPLIT_CONTENT_PAGE_SIZE . '</strong></article>'
        . '<article><span>Ansicht</span><strong>Inhalte</strong></article>'
        . '</section>';
    if ($pluginWarning !== '') {
        echo '<p role="alert">' . h($pluginWarning) . '</p>';
    }
    if ($pluginLinks !== []) {
        echo '<nav aria-label="Plugin-Links"><ul>';
        foreach ($pluginLinks as $link) {
            echo '<li><a href="' . h($link['url']) . '" rel="noopener noreferrer">'
                . h($link['label']) . '</a></li>';
        }
        echo '</ul></nav>';
    }
    if ($message !== '') {
        echo '<p role="status">' . h($message) . '</p>';
    }
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    if ($editNotFound) {
        echo '<p role="alert">Der Inhalt wurde nicht gefunden oder kann nicht bearbeitet werden.</p>';
    }
    if ($historyNotFound) {
        echo '<p role="alert">Der Fassungsverlauf wurde nicht gefunden.</p>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Redaktion">';
    if ($mergeReviews !== []) {
        echo '<section data-cms-tab="Abgleich"><h2>Manueller Abgleich erforderlich</h2>'
            . '<p>Die gespeicherte Fassung und der Altentwurf enthalten unterschiedliche Angaben. '
            . 'Bitte vergleichen und im Editor zusammenführen.</p><ul>';
        foreach ($mergeReviews as $review) {
            echo '<li><a href="admin.php?bearbeiten=' . rawurlencode($review['content_id']) . '#editor">'
                . h($review['title']) . '</a></li>';
        }
        echo '</ul></section>';
    }
    if ($historyContentId !== null) {
        $latestVersionNo = (int) $historyVersions[0]['version_no'];
        echo '<section data-cms-tab="Fassungsverlauf" data-cms-tab-active><h2>Fassungsverlauf</h2>'
            . '<form method="get" action="admin.php"><input type="hidden" name="versionen" value="'
            . h($historyContentId) . '"><label for="version-a">Vorherige Fassung</label>'
            . '<select id="version-a" name="version_a">';
        foreach ($historyVersions as $index => $version) {
            $selected = isset($_GET['version_a']) && is_string($_GET['version_a'])
                ? $_GET['version_a'] === $version['version_id'] : $index === min(1, count($historyVersions) - 1);
            echo '<option value="' . h($version['version_id']) . '"' . ($selected ? ' selected' : '') . '>Fassung '
                . (int) $version['version_no'] . ' · ' . h($version['title']) . '</option>';
        }
        echo '</select><label for="version-b">Neuere Fassung</label><select id="version-b" name="version_b">';
        foreach ($historyVersions as $index => $version) {
            $selected = isset($_GET['version_b']) && is_string($_GET['version_b'])
                ? $_GET['version_b'] === $version['version_id'] : $index === 0;
            echo '<option value="' . h($version['version_id']) . '"' . ($selected ? ' selected' : '') . '>Fassung '
                . (int) $version['version_no'] . ' · ' . h($version['title']) . '</option>';
        }
        echo '</select><button type="submit">Fassungen vergleichen</button></form>';
        if ($comparisonError !== '') {
            echo '<p role="alert">' . h($comparisonError) . '</p>';
        }
        if (is_array($comparison)) {
            echo '<h3>Vergleich: Fassung ' . $comparison['before_version'] . ' und '
                . $comparison['after_version'] . '</h3>'
                . '<p>Verglichen werden Titel, Adresse, Kurztext, Typ, Sprache, Format, Text, '
                . 'strukturierte Felder und Medienverknüpfungen. Vertrauliche oder nicht definierte '
                . 'Felder sind nur für Admins sichtbar.</p>';
            if ($comparison['changes'] === []) {
                echo '<p>Keine Unterschiede in diesen Feldern.</p>';
            }
            foreach ($comparison['changes'] as $change) {
                echo '<section><h4>' . h($change['label']) . '</h4><h5>Vorher</h5><pre>'
                    . h($change['before']) . '</pre><h5>Nachher</h5><pre>'
                    . h($change['after']) . '</pre></section>';
            }
        }
        echo '<ul class="content-list">';
        foreach ($historyVersions as $version) {
            $versionMetadata = json_decode($version['metadata_json'], true, 64, JSON_THROW_ON_ERROR);
            $legacySource = is_array($versionMetadata) && isset($versionMetadata['legacy_merge_source']);
            echo '<li><article><div class="cms-content-title-with-thumb">'
                . splitOverviewThumbnailHtml($coverUrls[$version['version_id']] ?? null, $themePlaceholder)
                . '<h3>Fassung ' . (int) $version['version_no'] . ' · '
                . h($version['title']) . ($legacySource ? ' · Übernommener Altentwurf' : '')
                . '</h3></div><p>' . h($version['created_at']) . ' · '
                . h($version['lifecycle']) . ' · ' . h($version['slug']) . ' · Sprache: ' . h($version['language']) . '</p>'
                . '<p><a href="preview.php?inhalt=' . rawurlencode($historyContentId) . '&amp;fassung='
                . rawurlencode($version['version_id']) . '">Gespeicherte Fassung ansehen</a></p>'
                . '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '"><input type="hidden" name="action" value="restore-version">'
                . '<input type="hidden" name="content_id" value="' . h($historyContentId) . '">'
                . '<input type="hidden" name="source_version_id" value="' . h($version['version_id']) . '">'
                . '<input type="hidden" name="version_no" value="' . $latestVersionNo . '">'
                . '<button type="submit">Als neuen Entwurf wiederherstellen</button></form></article></li>';
        }
        echo '</ul></section>';
    }
    if (is_array($editing) && $editing['body_error'] !== '') {
        echo '<p role="alert">' . h($editing['body_error']) . '</p>';
    }
    if (is_array($editing) && str_contains($editing['metadata_json'], '"legacy_working_draft_recovery"')) {
        $metadata = json_decode($editing['metadata_json'], true, 64, JSON_THROW_ON_ERROR);
        $recoveryId = is_array($metadata) ? ($metadata['legacy_working_draft_recovery']['draft_id'] ?? null) : null;
        if (is_string($recoveryId) && preg_match('/\A[a-f0-9]{32}\z/D', $recoveryId) === 1) {
            echo '<p role="status">Dieser Inhalt wurde aus einem Altentwurf übernommen. '
                . 'Nicht zugeordnete Altangaben sowie übernommene Felder und Medien müssen geprüft werden.';
            if ($user['role_key'] === 'admin') {
                echo ' <a href="admin-legacy-drafts.php?entwurf=' . rawurlencode($recoveryId) . '">Altstand ansehen</a>';
            }
            echo '</p>';
        }
    }
    if (is_array($editing) && $editing['body_error'] === '') {
        $hasLegacyReview = false;
        foreach ($legacyDrafts as $legacyDraft) {
            if ($legacyDraft['resolution_status'] === 'merge-review') {
                $hasLegacyReview = true;
            }
        }
        $editInput = ($mediaBrowse || $error !== '') && ($_POST['action'] ?? null) === 'save-draft'
            && ($_POST['content_id'] ?? null) === $editing['content_id'] ? $_POST : null;
        $editFieldInput = is_array($editInput['fields'] ?? null) ? $editInput['fields'] : [];
        $editMediaInput = is_array($editInput['media_ids'] ?? null) ? $editInput['media_ids'] : [];
        $editTopicInput = $editInput !== null && isset($editInput['topics_present'])
            && is_array($editInput['topic_ids'] ?? []) ? ($editInput['topic_ids'] ?? []) : $editing['topic_ids'];
        $editVersion = $editInput !== null && is_string($editInput['version_no'] ?? null)
            ? $editInput['version_no'] : (string) $editing['version_no'];
        $searchSummary = is_string($editing['summary']) ? trim($editing['summary']) : '';
        $searchTitle = $editing['title'] . ' · ' . $site['site_name'];
        $searchSlug = $editing['slug'];
        $searchAddress = preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $searchSlug) === 1
            ? 'index.php?seite=' . rawurlencode($searchSlug) : '';
        $editStatus = $editing['lifecycle'];
        $editStatusLabel = splitOverviewStatusLabel((string) $editStatus);
        require_once dirname(__DIR__) . '/core/app/split-compatibility-presentation.php';
        $compatibilityEditor = splitCompatibilityEditorHtml($editing['content_id']);
        echo '<section id="editor" data-cms-tab="Bearbeiten" data-cms-tab-active>'
            . '<header class="editor-edit-header"><div><span class="editor-edit-kicker">Fassung '
            . (int) $editing['version_no'] . ' · ' . h(splitContentTypeLabel($editing['role_key'])) . '</span>'
            . '<h2>' . h($editing['title']) . '</h2><p>Änderungen werden erst beim Speichern übernommen.</p></div>'
            . '<span class="cms-status cms-status--' . h($editStatus === 'published' ? 'published' : 'draft') . '">'
            . h($editStatusLabel) . '</span></header>'
            . (in_array($user['role_key'], ['admin', 'editor'], true) ? '<nav class="cms-tabs cms-page-tabs" aria-label="Inhaltseditor"><a href="admin.php?bearbeiten=' . rawurlencode($editing['content_id']) . '#editor" aria-current="page">Fassung</a><a href="admin.php?bearbeiten=' . rawurlencode($editing['content_id']) . '&amp;tab=recherche">Recherche</a></nav>' : '')
            . '<p class="editor-edit-note">Die Textvorschau öffnet die aktuellen Eingaben; die Fassungsansicht zeigt den gespeicherten Stand.</p>'
            . ($editInput !== null && $editVersion !== (string) $editing['version_no']
                ? '<p role="alert">Die gespeicherte Fassung hat sich geändert. Sichern Sie Ihre Eingaben und laden Sie die Seite neu.</p>' : '')
            . '<div class="cms-editor-layout"><form method="post" action="admin.php?bearbeiten='
            . rawurlencode($editing['content_id']) . '#editor" data-editor-form'
            . ' data-editor-backup-key="' . h($site['site_id'] . ':' . $user['user_id'] . ':' . $editing['content_id']) . '"'
            . ($editInput !== null ? ' data-editor-dirty="true"' : '') . '>'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="save-draft">'
            . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
            . '<input type="hidden" name="version_no" value="' . h($editVersion) . '">'
            . '<div class="cms-form-tabs" data-cms-tabs="Fassung bearbeiten"><div data-cms-tab="Grunddaten">'
            . '<label for="edit-title">Titel</label><input id="edit-title" name="title" required maxlength="180" value="'
            . h(is_string($editInput['title'] ?? null) ? $editInput['title'] : $editing['title']) . '">'
            . '<label for="edit-slug">Adresse</label><input id="edit-slug" name="slug" required maxlength="100" '
            . 'pattern="[a-z0-9]+(-[a-z0-9]+)*" value="'
            . h(is_string($editInput['slug'] ?? null) ? $editInput['slug'] : $editing['slug']) . '">'
            . '<label for="edit-summary">Kurztext</label><textarea id="edit-summary" name="summary" maxlength="500">'
            . h(is_string($editInput['summary'] ?? null) ? $editInput['summary'] : ($editing['summary'] ?? '')) . '</textarea>'
            . '</div><div data-cms-tab="Inhalt">'
            . (in_array($editing['body_format'], ['plain', 'structured'], true)
                ? '<label for="edit-body-format">Textformat</label><select id="edit-body-format" name="body_format">'
                    . '<option value="plain"' . (($editInput['body_format'] ?? $editing['body_format']) === 'plain' ? ' selected' : '') . '>Klartext</option>'
                    . '<option value="structured"' . (($editInput['body_format'] ?? $editing['body_format']) === 'structured' ? ' selected' : '') . '>Strukturierter Text</option></select>'
                    . '<p>Das Format ändert die Darstellung, nicht den gespeicherten Text. '
                    . 'Bitte vor der Veröffentlichung die Vorschau prüfen.</p>' : '')
            . '<label for="edit-body">Inhalt</label><textarea id="edit-body" name="body" rows="12" maxlength="200000">'
            . h(is_string($editInput['body'] ?? null) ? $editInput['body'] : $editing['editable_body']) . '</textarea>'
            . $compatibilityEditor
            . (in_array($editing['body_format'], ['plain', 'structured'], true)
                ? '<div data-editor-block-tools hidden><label for="edit-block-type">Block einfügen</label>'
                    . '<select id="edit-block-type" data-editor-block-type>'
                    . '<option value="heading">Überschrift</option><option value="list">Aufzählung</option>'
                    . '<option value="quote">Zitat</option><option value="faq">Frage und Antwort</option>'
                    . '<option value="opening-hours">Öffnungszeiten</option>'
                    . '<option value="person">Person</option><option value="source-note">Quellenhinweis</option><option value="media-transcript">Medien-Textalternative</option>'
                    . '<option value="cta">Handlungsaufruf (CTA)</option><option value="teaser">Teaserkarten</option>'
                    . '<option value="related">Weiterlesen (manuell)</option><option value="related-auto">Weiterlesen (Beziehungen)</option>'
                    . '<option value="content-list">Dynamische Inhaltsliste</option><option value="gallery">Bildergalerie</option>'
                    . '</select><button type="button" data-editor-block-insert>Block nach aktueller Zeile einfügen</button>'
                    . '<p>Nur für strukturierten Text. Vorlagentext im Inhaltsfeld ersetzen und Vorschau prüfen; '
                    . 'bestehender Text wird nicht ersetzt. Neue Öffnungszeiten sind zunächst für alle Tage geschlossen.</p>'
                    . '<p role="status" data-editor-block-status></p></div>'
                    . '<section class="cms-visual-blocks" data-visual-blocks hidden>'
                    . '<h3>Blockansicht</h3><p>Blöcke bearbeiten, verschieben oder entfernen. '
                    . 'Das Inhaltsfeld bleibt die maßgebliche Textfassung; Änderungen sind erst nach dem Speichern dauerhaft. '
                    . 'Öffnungszeiten-Wochenpläne müssen ausdrücklich übernommen werden; '
                    . 'weitere Angaben und unbekannte Blöcke bleiben als Text bearbeitbar.</p>'
                    . '<button type="button" data-visual-toggle>Blockansicht öffnen</button> '
                    . '<button type="button" data-visual-refresh hidden>Blöcke neu einteilen</button> '
                    . '<button type="button" data-visual-undo hidden>Letzte Blockänderung rückgängig</button>'
                    . '<p data-visual-status role="status" aria-live="polite"></p>'
                    . '<div data-visual-list hidden></div></section>'
                    . '<p>Strukturierter Text unterstützt FAQ- und Öffnungszeitenblöcke, Personen- und Quellenhinweise, CTA, Teaser, Weiterlesen und dynamische Inhaltslisten. '
                    . 'Manuelle Verweise verwenden die Inhaltskennung eines veröffentlichten Inhalts (siehe dessen Editoradresse). '
                    . 'Aktuelle Inhaltskennung: <code>' . h($editing['content_id']) . '</code>. '
                    . 'Die dynamische Liste enthält bis zu zwölf veröffentlichte, gelistete Inhalte des gewählten Typs. '
                    . 'Die Galerie verwendet Medienkennungen nur für in dieser Fassung zugeordnete, freigegebene Bilder. '
                    . 'Automatisches Weiterlesen verwendet ausdrücklich die Inhaltskennung und ihre bestehenden relatedTo-Beziehungen. '
                    . 'Bildverweise stehen jeweils in einer eigenen Zeile: <code>![Beschreibung](media:0123456789abcdef0123456789abcdef)</code> '
                    . 'mit der 32-stelligen Medienkennung aus der Medienbibliothek. Alte numerische Bildverweise '
                    . 'wie <code>![Beschreibung](media:123)</code> bleiben gültig. Bilder werden nur angezeigt, '
                    . 'wenn das zugeordnete Medium in dieser Fassung verknüpft und freigegeben ist. '
                    . 'Dies gilt auch für eindeutig zugeordnete alte Archivbildpfade. '
                    . 'Die öffentliche Seite bietet für freigegebene Bildblöcke eine Bilderübersicht. '
                    . 'Ungültige oder noch nicht unterstützte Funktionsblöcke und ungültige Bildangaben '
                    . 'verhindern die Veröffentlichung.</p>'
                    . '<details><summary>Beispiele für Funktionsblöcke</summary><p>Jeden Block in eine eigene Zeile einsetzen:</p><pre>'
                    . h(':::block faq {"frage":"Eine Frage?","antwort":"Die Antwort."}' . "\n"
                        . ':::block opening-hours {"timezone":"Europe/Berlin","week":{"mon":[["08:00","12:00"]]}}' . "\n"
                        . ':::block person {"name":"Name","lebensdaten":"Lebensdaten","text":"Beschreibung","quelle":"Quelle"}' . "\n"
                        . ':::block source-note {"beleg":"Beleg","hinweis":"Hinweis"}')
                    . '</pre></details>' : '')
            . '</div>'
            . '<div data-cms-tab="Zusatzangaben"' . ($mediaBrowse && $editInput !== null ? ' data-cms-tab-active' : '') . '>'
            ;
        if ($editing['role_key'] === 'chronology') {
            $eventDate = is_string($editInput['event_date'] ?? null) ? $editInput['event_date']
                : ($editing['type_metadata']->chronology_event_date ?? '');
            echo '<label for="event-date">Ereignisdatum (z. B. 0860, um 860, im 19. Jahrhundert oder JJJJ-MM-TT)</label>'
                . '<input id="event-date" name="event_date" maxlength="32" value="' . h($eventDate) . '">';
        }
        echo splitTopicSelect($availableTopics, $editTopicInput, $editing['content_id']);
        foreach ($legacyDrafts as $legacyDraft) {
            $legacySnapshot = json_decode($legacyDraft['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($legacySnapshot) || array_is_list($legacySnapshot)) {
                throw new SplitRuntimeException('Der Altentwurf enthält keinen gültigen Snapshot.');
            }
            if ($legacyDraft['resolution_status'] === 'merge-review') {
                echo '<section><h3>Altentwurf manuell abgleichen</h3>'
                    . '<p>Die aktuelle Fassung blieb unverändert. Vergleichen Sie die gesicherten Angaben '
                    . 'und übernehmen Sie die gewünschte Zusammenführung in die Felder oben.</p>'
                    . '<h4>Kurztext der Basisfassung</h4><pre>' . h($legacyDraft['base_summary'] ?? '') . '</pre>'
                    . '<h4>Kurztext des Altentwurfs</h4><pre>'
                    . h(is_string($legacySnapshot['excerpt'] ?? null) ? $legacySnapshot['excerpt'] : '') . '</pre></section>';
            }
            echo '<details><summary>Gesicherte Altangaben ansehen</summary><pre>'
                . h(json_encode($legacySnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) . '</pre></details>';
        }
        if ($hasLegacyReview) {
            echo '<label><input type="checkbox" name="resolve_legacy_merge" value="1"' . (($editInput['resolve_legacy_merge'] ?? null) === '1' ? ' checked' : '') . '> '
                . 'Ich habe den Altentwurf geprüft und die Angaben manuell zusammengeführt.</label>';
        }
        if ($editing['field_definitions'] !== []) {
            echo '<fieldset><legend>Strukturierte Felder</legend>';
            foreach ($editing['field_definitions'] as $definition) {
                if ($definition['sensitive'] && $user['role_key'] !== 'admin') {
                    continue;
                }
                $fieldKey = $definition['field_key'];
                $value = $editing['field_values'][$fieldKey] ?? null;
                $inputId = 'field-' . $fieldKey;
                $label = h($definition['label']);
                $description = h($fieldKey . ' · ' . $definition['completeness_policy'])
                    . ($definition['public_visible'] ? ' · öffentlich freigegeben' : '')
                    . ($definition['sensitive'] ? ' · vertraulich' : '');
                $rules = splitFieldRules($definition['value_type'], $definition['validation_rules_json']);
                if (isset($rules['min_length'])) {
                    $description .= ' · mindestens ' . $rules['min_length'] . ' Zeichen';
                }
                if (isset($rules['max_length'])) {
                    $description .= ' · höchstens ' . $rules['max_length'] . ' Zeichen';
                }
                if (isset($rules['min_date'])) {
                    $description .= ' · frühestens ' . h($rules['min_date']);
                }
                if (isset($rules['max_date'])) {
                    $description .= ' · spätestens ' . h($rules['max_date']);
                }
                if ($definition['value_type'] === 'boolean') {
                    if ($editInput !== null) {
                        $value = ($editFieldInput[$fieldKey] ?? null) === '1';
                    }
                    echo '<label for="' . h($inputId) . '"><input id="' . h($inputId) . '" type="checkbox" '
                        . 'name="fields[' . h($fieldKey) . ']" value="1"' . ($value ? ' checked' : '') . '> '
                        . $label . '</label><small>' . $description . '</small>';
                    continue;
                }
                if ($editInput !== null && is_string($editFieldInput[$fieldKey] ?? null)) {
                    $valueText = $editFieldInput[$fieldKey];
                } elseif ($definition['value_type'] === 'json') {
                    $valueText = $value === null ? '' : json_encode(
                        $value,
                        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
                    );
                } else {
                    $valueText = is_scalar($value) ? (string) $value : '';
                }
                echo '<label for="' . h($inputId) . '">' . $label . '</label>';
                if (in_array($definition['value_type'], ['textarea', 'json'], true)) {
                    echo '<textarea id="' . h($inputId) . '" name="fields[' . h($fieldKey)
                        . ']" rows="5" maxlength="20000">' . h($valueText) . '</textarea>';
                } else {
                    $inputType = in_array($definition['value_type'], ['number', 'date', 'url'], true)
                        ? $definition['value_type'] : 'text';
                    echo '<input id="' . h($inputId) . '" type="' . h($inputType) . '" name="fields['
                        . h($fieldKey) . ']"' . ($inputType === 'number' ? ' step="any"' : '')
                        . ' maxlength="20000" value="' . h($valueText) . '">';
                }
                echo '<small>' . $description . '</small>';
            }
            echo '<p>Fehlende Angaben erzeugen Redaktionsaufgaben, sperren die Veröffentlichung aber nicht.</p></fieldset>';
        }
        echo '<fieldset><legend>Verknüpfte Medien</legend>';
        $selectedMediaIds = $editInput !== null ? $editMediaInput : array_values(array_unique(array_column($editing['media_usages'], 'media_id')));
        $coverInput = is_string($editInput['cover_media_id'] ?? null) ? $editInput['cover_media_id'] : '__keep';
        $currentCovers = array_filter($editing['media_usages'], static fn(array $usage): bool => $usage['usage_role'] === 'cover');
        echo splitMediaPickerRender($database, $site['site_id'], $editInput, $selectedMediaIds, 'edit', $coverInput, count($currentCovers));
        echo '</fieldset></div></div>';
        echo '<div class="cms-editor-actions"><button type="submit">Als Entwurf speichern</button>'
            . '<button type="submit" formaction="preview-unsaved.php" formtarget="_blank" '
            . 'formnovalidate data-editor-preview>Ungespeicherten Text ansehen</button>'
            . '<button type="submit" formaction="preview-unsaved.php" formtarget="_blank" '
            . 'name="release_check" value="1" formnovalidate data-editor-preview>Text auf Barrierefreiheit prüfen</button>'
            . '<span class="cms-editor-state" data-editor-state aria-live="polite">'
            . ($editInput !== null ? 'Nicht gespeichert – bitte Fehler prüfen' : 'Gespeicherte Fassung geladen') . '</span>'
            . '</div><section data-editor-backup hidden>'
            . '<h3>Automatische Tab-Sicherung</h3><p>Optional: Eingaben werden unverschlüsselt in diesem Browser-Tab '
            . 'zwischengespeichert, nicht auf dem Server. Beim Schließen des Tabs können sie verloren gehen. '
            . 'Auf gemeinsam genutzten Geräten nur nach sorgfältiger Prüfung aktivieren.</p>'
            . '<button type="button" data-editor-backup-toggle>Tab-Sicherung aktivieren</button> '
            . '<button type="button" data-editor-backup-restore hidden>Sicherung wiederherstellen</button> '
            . '<button type="button" data-editor-backup-show hidden>Sicherung ansehen</button> '
            . '<button type="button" data-editor-backup-delete hidden>Sicherung löschen</button>'
            . '<p data-editor-backup-status role="status" aria-live="polite"></p>'
            . '<pre data-editor-backup-content hidden></pre></section>'
            . '<section data-editor-server-backup hidden><h3>Serverseitige Editor-Sicherung</h3>'
            . '<p>Optional: Die Eingaben dieses Formulars werden nach Änderungen unverschlüsselt im privaten '
            . 'Serverbestand gespeichert. Die Sicherung ist konten- und rollenbezogen, keine gespeicherte '
            . 'Fassung und keine Veröffentlichung. Vorhandene Sicherungen bleiben bis zum Löschen erhalten.</p>'
            . '<p><a href="admin-editor-saves.php">Meine Server-Sicherungen verwalten</a></p>'
            . '<button type="button" data-server-backup-toggle>Server-Sicherung aktivieren</button> '
            . '<button type="button" data-server-backup-restore hidden>Sicherung übernehmen</button> '
            . '<button type="button" data-server-backup-show hidden>Sicherung ansehen</button> '
            . '<button type="button" data-server-backup-delete hidden>Sicherung löschen</button>'
            . '<p data-server-backup-status role="status" aria-live="polite"></p>'
            . '<pre data-server-backup-content hidden></pre></section>'
            . '<section class="cms-live-preview" data-live-preview>'
            . '<button type="button" data-live-preview-toggle hidden>Live-Vorschau aktivieren</button>'
            . '<p data-live-preview-status role="status" aria-live="polite"></p>'
            . '<iframe title="Live-Vorschau ungespeicherter Texte" sandbox data-live-preview-frame hidden></iframe>'
            . '</section></form><aside class="cms-editor-inspector" aria-label="Fassungsinformationen">'
            . '<h3>Fassung</h3><p><span class="cms-status'
            . ($editing['lifecycle'] === 'published' && !is_string($editing['scheduled_at']) ? ' cms-status--published' : '') . '">'
            . (is_string($editing['scheduled_at']) ? 'Geplant'
                : ($editing['lifecycle'] === 'published' ? 'Veröffentlicht' : 'Entwurf')) . '</span></p>'
            . '<dl><dt>Version</dt><dd>' . (int) $editing['version_no'] . '</dd>'
            . '<dt>Typ</dt><dd>' . h(splitContentTypeLabel($editing['role_key'])) . '</dd>'
            . '<dt>Sprache</dt><dd>' . h($editing['language']) . '</dd>'
            . '<dt>Erstellt</dt><dd>' . h($editing['created_at']) . '</dd></dl>'
            . '<p><a href="preview.php?inhalt=' . rawurlencode($editing['content_id'])
            . '&amp;fassung=' . rawurlencode($editing['version_id']) . '">Gespeicherte Fassung ansehen</a></p>'
            . '<p><a href="admin.php?versionen=' . rawurlencode($editing['content_id']) . '">Fassungsverlauf</a></p>';
        echo '<form method="post" action="admin.php" data-confirm="Nicht gespeicherte Änderungen gehen verloren. Inhaltstyp ändern?">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="change-type">'
            . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
            . '<input type="hidden" name="version_no" value="' . (int) $editing['version_no'] . '">'
            . '<label for="change-content-type">Inhaltstyp ändern</label><select id="change-content-type" name="role_key">';
        foreach ($contentRoles as $role) {
            echo '<option value="' . h($role) . '"' . ($role === $editing['role_key'] ? ' selected' : '') . '>'
                . h(splitContentTypeLabel($role)) . '</option>';
        }
        echo '</select><button type="submit">Typ als Entwurf ändern</button>'
            . '<p>Bitte zuerst Änderungen im Editor speichern. Die bisherige Fassung bleibt erhalten.</p></form>';
        if (in_array($editing['lifecycle'], ['draft', 'published'], true)) {
            echo splitChildArticleForm($database,$site['site_id'],$editing,($_GET['child']??null)==='changed');
            echo splitContentLayoutForm($editing, ($_GET['layout'] ?? null) === 'changed');
            echo splitCompatibilitySectionsForm($editing,($_GET['sections']??null)==='changed');
        if ($user['role_key'] === 'admin') echo '<p><a href="admin-captions.php?inhalt=' . rawurlencode($editing['content_id']) . '">Untertitel und Medien-Textspuren bearbeiten</a></p>';
        }
        if ($editing['lifecycle'] === 'draft') {
            echo '<form method="post" action="admin.php?bearbeiten=' . rawurlencode($editing['content_id'])
                . '#editor" data-confirm="Nicht gespeicherte Änderungen gehen verloren. Sprache ändern?">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="change-language">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<input type="hidden" name="version_no" value="' . (int) $editing['version_no'] . '">'
                . '<label for="change-language">Sprache ändern</label><input id="change-language" name="language" '
                . 'value="' . h($editing['language']) . '" pattern="[a-z]{2}(-[A-Z]{2})?" maxlength="5" required>'
                . '<button type="submit">Sprache als Entwurf ändern</button>'
                . '<p>Sprachcode wie de oder de-DE. Zuerst Änderungen im Editor speichern; '
                . 'die bisherige Fassung bleibt erhalten. Dies erstellt keine Übersetzung.</p></form>';
        }
        echo '<details><summary>Suchvorschau</summary>'
            . '<p>Orientierung für die gespeicherte Fassung. Suchmaschinen können die Darstellung ändern; '
            . 'öffentlich sichtbar sind nur veröffentlichte Fassungen.</p>'
            . '<p><strong>' . h($searchTitle) . '</strong><br>'
            . ($searchAddress === '' ? 'Keine gültige Adresse.' : h($searchAddress)) . '<br>'
            . ($searchSummary === '' ? 'Kein Kurztext vorhanden.' : h($searchSummary)) . '</p>'
            . '<p>Titel: ' . mb_strlen($searchTitle, 'UTF-8') . ' Zeichen. Kurztext: '
            . mb_strlen($searchSummary, 'UTF-8') . ' Zeichen'
            . (mb_strlen($searchSummary, 'UTF-8') > 160 ? ' · Kürzung prüfen (Orientierung: 160).' : '.') . '</p></details>';
        if ($editing['lifecycle'] === 'draft') {
            if ($site['require_review_before_publish']) {
                echo '<p>Vor der Veröffentlichung muss diese gespeicherte Fassung freigegeben sein. '
                    . '<a href="admin-workflow.php?content=' . rawurlencode($editing['content_id'])
                    . '&amp;version=' . rawurlencode($editing['version_id']) . '">Prüfung anfragen</a></p>';
            }
            if ($site['require_complete_fields_before_publish']) {
                $required = splitMissingRequiredFieldQuery($database);
                $required->execute(['version' => $editing['version_id'], 'site' => $site['site_id'], 'role' => $editing['role_key']]);
                $missing = splitMissingRequiredFieldLabels($required->fetchAll(PDO::FETCH_ASSOC), $user['role_key'] === 'admin');
                echo '<p>Für Veröffentlichung und Planung müssen die Pflichtfelder der gespeicherten Fassung ausgefüllt sein.'
                    . ($missing === [] ? '' : ' Fehlende Pflichtfelder: ' . h(implode(', ', $missing)) . '.')
                    . '</p>';
            }
            echo '<form method="post" action="admin.php" data-editor-publish>'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="publish">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<input type="hidden" name="version_no" value="' . (int) $editing['version_no'] . '">'
                . '<button type="submit">Gespeicherte Fassung veröffentlichen</button></form>';
            echo '<form method="post" action="admin.php" data-editor-publish="schedule">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="schedule">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<input type="hidden" name="version_no" value="' . (int) $editing['version_no'] . '">'
                . '<label for="schedule-at">Veröffentlichungstermin (UTC)</label>'
                . '<input id="schedule-at" type="datetime-local" name="scheduled_at" required>'
                . '<p>Die Eingabe verwendet UTC, nicht die lokale Uhrzeit. Text- und gegebenenfalls Prüfentscheidung '
                . 'werden bei der Planung geprüft. Spätere Änderungen an Inhalt oder Prüfeinstellungen ändern den Termin nicht; '
                . 'nehmen Sie ihn bei Bedarf im Kalender zurück.</p>'
                . '<button type="submit">Gespeicherte Fassung planen</button></form>';
        } elseif (is_string($editing['scheduled_at'])) {
            echo '<p>Geplanter Termin: <time datetime="' . h($editing['scheduled_at']) . '">'
                . h($editing['scheduled_at']) . '</time>. <a href="admin-calendar.php">Im Redaktionskalender verwalten</a></p>';
        }
        echo '</aside></div></section>';
    }
    if (is_array($editing)) {
        echo '<section id="relations" data-cms-tab="Beziehungen"><h2>Inhaltsbeziehungen</h2>';
        echo '<h3>Öffentliche Übersetzungen</h3><p>Verknüpfen Sie unabhängig bearbeitete Inhalte ausdrücklich '
            . 'als Übersetzungen. Der Inhalt wird nicht automatisch übersetzt. Öffentliche Links erscheinen '
            . 'nur für veröffentlichte Inhalte desselben Typs mit unterschiedlichen, eindeutigen Sprachen. '
            . 'Jede Beziehung verknüpft genau zwei Inhalte. Die Auswahl zeigt höchstens 500 passende Ziele; '
            . 'maßgeblich ist der Stand beim Verknüpfen.</p>';
        if ($editing['translations'] !== []) {
            echo '<ul>';
            foreach ($editing['translations'] as $translation) {
                echo '<li>' . h($translation['title'] ?? $translation['other_id']) . ' · '
                    . h($translation['language'] ?? 'unbekannt')
                    . ($translation['deleted_at'] === null ? '' : ' · gelöscht')
                    . '<form method="post" action="admin.php?bearbeiten=' . rawurlencode($editing['content_id'])
                    . '#relations" data-confirm="Übersetzungsbeziehung entfernen?">'
                    . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                    . '<input type="hidden" name="action" value="remove-translation">'
                    . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                    . '<input type="hidden" name="relation_id" value="' . h($translation['relation_id']) . '">'
                    . '<button type="submit">Verknüpfung entfernen</button></form></li>';
            }
            echo '</ul>';
        } else {
            echo '<p>Keine Übersetzungen verknüpft.</p>';
        }
        if ($editing['translation_targets'] !== []) {
            echo '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '"><input type="hidden" name="action" value="add-relation">'
                . '<input type="hidden" name="relation_type" value="translation-public">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<label for="translation-target">Übersetzung verknüpfen</label>'
                . '<select id="translation-target" name="target_content_id">';
            foreach ($editing['translation_targets'] as $target) {
                echo '<option value="' . h($target['content_id']) . '">' . h($target['title'])
                    . ' · ' . h($target['language']) . ' · ' . h($target['slug']) . '</option>';
            }
            echo '</select><button type="submit">Übersetzung verknüpfen</button></form>';
        } else {
            echo '<p>Keine passenden, noch verknüpfbaren Sprachfassungen verfügbar.</p>';
        }
        echo '<h3>Weitere Beziehungen</h3>';
        if ($editing['relations'] === []) {
            echo '<p>Noch keine ausgehenden Beziehungen.</p>';
        } else {
            echo '<ul class="content-list">';
            foreach ($editing['relations'] as $relation) {
                echo '<li><article><h3>' . h($relation['relation_type']) . ' · '
                    . h($relation['target_title'] ?? $relation['to_content_id']) . '</h3><p>'
                    . h($relation['target_role'] ?? '') . ' · ' . h($relation['target_slug'] ?? '')
                    . ' · Reihenfolge ' . (int) $relation['sort_order']
                    . ($relation['label'] === null ? '' : ' · ' . h($relation['label'])) . '</p>'
                    . '<p><a href="admin.php?bearbeiten=' . rawurlencode($relation['to_content_id'])
                    . '">Zielinhalt bearbeiten</a></p></article></li>';
            }
            echo '</ul>';
        }
        if ($editing['relation_targets'] === []) {
            echo '<p>Es gibt noch keine anderen Inhalte, die verknüpft werden können.</p>';
        } else {
            echo '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '"><input type="hidden" name="action" value="add-relation">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<label for="relation-target">Zielinhalt</label><select id="relation-target" name="target_content_id">';
            foreach ($editing['relation_targets'] as $target) {
                echo '<option value="' . h($target['content_id']) . '">' . h($target['title'])
                    . ' · ' . h($target['role_key']) . ' · ' . h($target['slug']) . '</option>';
            }
            echo '</select><label for="relation-type">Beziehungstyp</label><input id="relation-type" '
                . 'name="relation_type" required maxlength="64" pattern="(?:belongsTo|relatedTo|[a-z][a-z0-9_\\-]*)" list="relation-types">'
                . '<datalist id="relation-types"><option value="belongsTo">Gehört zu (Thema/Kategorie)</option>'
                . '<option value="relatedTo">Verwandter Inhalt</option><option value="cites">Zitiert</option></datalist>'
                . '<label for="relation-label">Bezeichnung (optional)</label><input id="relation-label" '
                . 'name="label" maxlength="240"><label for="relation-order">Reihenfolge</label>'
                . '<input id="relation-order" name="sort_order" type="number" min="-100000" max="100000" value="0">'
                . '<button type="submit">Beziehung hinzufügen</button></form>';
        }
        echo '</section>';
    }
    if (is_array($editing)) {
        echo '<section id="evidence" data-cms-tab="Quellenbezüge"><h2>Quellenbezüge</h2>';
        if ($editing['evidence_links'] === []) {
            echo '<p>Noch keine Quellenbezüge erfasst.</p>';
        } else {
            echo '<ul class="content-list">';
            foreach ($editing['evidence_links'] as $evidence) {
                echo '<li><article><h3>' . h($evidence['relation_type']) . ' · '
                    . h($evidence['source_title'] ?? $evidence['source_content_id']) . '</h3><p>'
                    . 'Prüfstatus: ' . h($evidence['review_status'])
                    . ($evidence['block_id'] === null ? '' : ' · Block ' . h($evidence['block_id']))
                    . ($evidence['locator'] === null ? '' : ' · ' . h($evidence['locator'])) . '</p>'
                    . '<p><a href="admin.php?bearbeiten=' . rawurlencode($evidence['source_content_id'])
                    . '">Quelleninhalt bearbeiten</a></p>';
                if ($user['role_key'] === 'admin') {
                    foreach (['verified' => 'Als geprüft markieren', 'rejected' => 'Als abgelehnt markieren'] as $status => $label) {
                        if ($evidence['review_status'] === $status) {
                            continue;
                        }
                        echo '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="'
                            . h(csrfToken()) . '"><input type="hidden" name="action" value="review-evidence">'
                            . '<input type="hidden" name="evidence_id" value="' . h($evidence['evidence_id']) . '">'
                            . '<input type="hidden" name="review_status" value="' . h($status) . '">'
                            . '<button type="submit">' . h($label) . '</button></form>';
                    }
                }
                echo '</article></li>';
            }
            echo '</ul>';
        }
        if ($editing['relation_targets'] === []) {
            echo '<p>Es gibt noch keine Quelleninhalte, die verknüpft werden können.</p>';
        } else {
            echo '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '"><input type="hidden" name="action" value="add-evidence">'
                . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
                . '<label for="evidence-source">Quelleninhalt</label><select id="evidence-source" name="source_content_id">';
            foreach ($editing['relation_targets'] as $target) {
                echo '<option value="' . h($target['content_id']) . '">' . h($target['title'])
                    . ' · ' . h($target['role_key']) . ' · ' . h($target['slug']) . '</option>';
            }
            echo '</select><label for="evidence-type">Bezugstyp</label><input id="evidence-type" '
                . 'name="relation_type" required maxlength="64" pattern="[a-z][a-z0-9_-]*">'
                . '<label for="evidence-block">Block-ID (optional)</label><input id="evidence-block" '
                . 'name="block_id" maxlength="128" pattern="[A-Za-z0-9._:-]*">'
                . '<label for="evidence-locator">Fundstelle (optional)</label><input id="evidence-locator" '
                . 'name="locator" maxlength="500"><button type="submit">Quellenbezug hinzufügen</button></form>'
                . '<p>Neue Quellenbezüge bleiben unveröffentlicht, bis ein Admin sie geprüft hat.</p>';
        }
        echo '</section>';
    }
    if ($user['role_key'] === 'admin') {
        $usersQuery = $cms->prepare(
            'SELECT u.user_id, u.login_name, u.display_name, u.email, u.status, r.role_key '
            . 'FROM cms_users u LEFT JOIN cms_user_roles r '
            . 'ON r.site_id = u.site_id AND r.user_id = u.user_id '
            . 'WHERE u.site_id = :site_id ORDER BY u.login_name COLLATE NOCASE'
        );
        $usersQuery->execute(['site_id' => $site['site_id']]);
        $users = $usersQuery->fetchAll();
        echo '<details id="benutzer" data-cms-tab="Benutzer"><summary>Benutzer und Rollen</summary>'
            . '<p>' . count($users) . ' Benutzerkonten. Rollen und Kontostatus gelten nach dem Speichern.</p>'
            . '<ul class="admin-compact-list" data-cms-paginate data-cms-page-size="10">';
        foreach ($users as $account) {
            $roleLabel = match ($account['role_key']) {
                'admin' => 'Admin', 'editor' => 'Redaktion', 'reviewer' => 'Prüfung', default => 'Keine Rolle',
            };
            echo '<li><details class="admin-compact-item"><summary><span><strong>' . h($account['display_name'])
                . '</strong><small>' . h($account['login_name']) . ($account['email'] === null ? '' : ' · ' . h($account['email']))
                . '</small></span><span class="admin-compact-badge">' . h($roleLabel) . ' · '
                . ($account['status'] === 'active' ? 'Aktiv' : 'Deaktiviert') . '</span></summary>'
                . '<div class="admin-compact-body"><form method="post" action="admin.php#benutzer">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="set-user-access">'
                . '<input type="hidden" name="user_id" value="' . h($account['user_id']) . '">'
                . '<label for="role-' . h($account['user_id']) . '">Rolle</label><select id="role-'
                . h($account['user_id']) . '" name="role_key"><option value="admin"'
                . ($account['role_key'] === 'admin' ? ' selected' : '') . '>Admin</option><option value="editor"'
                . ($account['role_key'] === 'editor' ? ' selected' : '') . '>Redaktion</option>'
                . '<option value="reviewer"' . ($account['role_key'] === 'reviewer' ? ' selected' : '')
                . '>Prüfung (nur lesen)</option></select>'
                . '<label for="status-' . h($account['user_id']) . '">Status</label><select id="status-'
                . h($account['user_id']) . '" name="status"><option value="active"'
                . ($account['status'] === 'active' ? ' selected' : '') . '>Aktiv</option><option value="disabled"'
                . ($account['status'] === 'disabled' ? ' selected' : '') . '>Deaktiviert</option></select>'
                . '<button type="submit">Zugriff speichern</button></form>'
                . '<details><summary>Kennwort zurücksetzen</summary>'
                . '<form method="post" action="admin.php#benutzer">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="reset-user-password">'
                . '<input type="hidden" name="user_id" value="' . h($account['user_id']) . '">'
                . '<label for="password-' . h($account['user_id']) . '">Neues Kennwort (mindestens 16 Zeichen, höchstens 72 Bytes)</label>'
                . '<input id="password-' . h($account['user_id']) . '" name="password" type="password" required '
                . 'minlength="16" maxlength="72" autocomplete="new-password">'
                . '<label for="password-confirm-' . h($account['user_id']) . '">Neues Kennwort wiederholen</label>'
                . '<input id="password-confirm-' . h($account['user_id']) . '" name="password_confirm" type="password" '
                . 'required minlength="16" maxlength="72" autocomplete="new-password">'
                . '<p>Alle bestehenden Sitzungen dieses Kontos werden ungültig.</p>'
                . '<button type="submit">Kennwort zurücksetzen</button></form></details></div></details></li>';
        }
        echo '</ul><details class="admin-compact-create"><summary>Benutzerkonto anlegen</summary>'
            . '<form method="post" action="admin.php#benutzer">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="create-user">'
            . '<label for="new-login">Login</label><input id="new-login" name="login_name" required maxlength="64" autocomplete="username">'
            . '<label for="new-display-name">Anzeigename</label><input id="new-display-name" name="display_name" required maxlength="120">'
            . '<label for="new-email">E-Mail</label><input id="new-email" name="email" type="email" maxlength="254" autocomplete="email">'
            . '<label for="new-role">Rolle</label><select id="new-role" name="role_key"><option value="editor">Redaktion</option>'
            . '<option value="reviewer">Prüfung (nur lesen)</option><option value="admin">Admin</option></select>'
            . '<label for="new-password">Kennwort (mindestens 16 Zeichen, höchstens 72 Bytes)</label><input id="new-password" name="password" '
            . 'type="password" required minlength="16" maxlength="72" autocomplete="new-password">'
            . '<button type="submit">Benutzer anlegen</button></form></details></details>';

        $fieldDefinitions = $database->prepare(
            'SELECT role_key, field_key, value_type, label, public_visible, sensitive, completeness_policy, validation_rules_json '
            . 'FROM content_field_definitions WHERE site_id = :site_id ORDER BY role_key, field_key'
        );
        $fieldDefinitions->execute(['site_id' => $site['site_id']]);
        echo '<details id="felddefinitionen" data-cms-tab="Felddefinitionen"><summary>Strukturierte Felddefinitionen</summary>';
        $definitions = $fieldDefinitions->fetchAll();
        if ($definitions !== []) {
            echo '<p>' . count($definitions) . ' Felddefinitionen.</p><ul class="admin-compact-list" data-cms-paginate data-cms-page-size="10">';
            foreach ($definitions as $definition) {
                $rules = splitFieldRules($definition['value_type'], $definition['validation_rules_json']);
                echo '<li class="admin-compact-line"><strong>' . h($definition['label']) . '</strong><p>'
                    . h($definition['role_key'] . '.' . $definition['field_key']) . ' · '
                    . h($definition['value_type']) . ' · ' . h($definition['completeness_policy'])
                    . ($definition['public_visible'] ? ' · öffentlich freigegeben' : '')
                    . ($definition['sensitive'] ? ' · vertraulich' : '')
                    . (isset($rules['min_length']) ? ' · mindestens ' . $rules['min_length'] . ' Zeichen' : '')
                    . (isset($rules['max_length']) ? ' · höchstens ' . $rules['max_length'] . ' Zeichen' : '')
                    . (isset($rules['min_date']) ? ' · frühestens ' . h($rules['min_date']) : '')
                    . (isset($rules['max_date']) ? ' · spätestens ' . h($rules['max_date']) : '')
                    . '</p></li>';
            }
            echo '</ul>';
        } else {
            echo '<p>Noch keine strukturierten Felder definiert.</p>';
        }
        echo '<details class="admin-compact-create"><summary>Felddefinition anlegen oder ändern</summary>'
            . '<p>Zum Ändern denselben Inhaltstyp und Feldschlüssel eingeben. Bestehende Regeln bleiben ohne Auswahl erhalten.</p>'
            . '<form method="post" action="admin.php#felddefinitionen"><input type="hidden" name="csrf" value="'
            . h(csrfToken()) . '"><input type="hidden" name="action" value="save-field-definition">'
            . '<label for="field-role">Inhaltstyp-Schlüssel</label><input id="field-role" name="role_key" required '
            . 'maxlength="64" pattern="[a-z][a-z0-9_-]*">'
            . '<label for="field-key">Feldschlüssel</label><input id="field-key" name="field_key" required '
            . 'maxlength="64" pattern="[a-z][a-z0-9_-]*">'
            . '<label for="field-label">Bezeichnung</label><input id="field-label" name="label" required maxlength="240">'
            . '<label for="field-type">Werttyp</label><select id="field-type" name="value_type">'
            . '<option value="text">Text</option><option value="textarea">Mehrzeiliger Text</option>'
            . '<option value="number">Zahl</option><option value="boolean">Ja/Nein</option>'
            . '<option value="date">Datum</option><option value="url">URL</option><option value="json">JSON</option></select>'
            . '<label for="field-policy">Vollständigkeit</label><select id="field-policy" name="completeness_policy">'
            . '<option value="required">Erforderlich (Aufgabe bei Lücke)</option>'
            . '<option value="recommended">Empfohlen (Aufgabe bei Lücke)</option>'
            . '<option value="optional">Optional</option></select>'
            . '<label><input type="checkbox" name="update_validation" value="1"> Feldregeln ändern</label>'
            . '<p>Zeichenlängen gelten für Textfelder, Datumsgrenzen für Datumsfelder. '
            . 'Leere Grenzen entfernen die jeweilige Regel; '
            . 'ohne Auswahl bleiben bestehende Regeln unverändert.</p>'
            . '<label for="field-min-length">Minimale Zeichenlänge</label><input id="field-min-length" '
            . 'name="min_length" type="number" min="0" max="20000">'
            . '<label for="field-max-length">Maximale Zeichenlänge</label><input id="field-max-length" '
            . 'name="max_length" type="number" min="0" max="20000">'
            . '<label for="field-min-date">Frühestes Datum</label><input id="field-min-date" '
            . 'name="min_date" type="date">'
            . '<label for="field-max-date">Spätestes Datum</label><input id="field-max-date" '
            . 'name="max_date" type="date">'
            . '<label><input type="checkbox" name="public_visible" value="1"> Öffentlich freigegeben</label>'
            . '<label><input type="checkbox" name="sensitive" value="1"> Vertraulich</label>'
            . '<button type="submit">Felddefinition speichern</button></form></details></details>';

        $auditQuery = $cms->prepare(
            'SELECT e.action, e.object_type, e.object_id, e.created_at, e.details_json, u.login_name '
            . 'FROM cms_audit_events e LEFT JOIN cms_users u '
            . 'ON u.site_id = e.site_id AND u.user_id = e.actor_id '
            . 'WHERE e.site_id = :site_id ORDER BY e.created_at DESC LIMIT 100'
        );
        $auditQuery->execute(['site_id' => $site['site_id']]);
        $events = $auditQuery->fetchAll();
        echo '<details data-cms-tab="Letzte Änderungen"><summary>Letzte Änderungen</summary>';
        if ($events === []) {
            echo '<p>Noch keine protokollierten Änderungen.</p>';
        } else {
            echo '<ul class="content-list">';
            foreach ($events as $event) {
                echo '<li><article><p>' . h($event['created_at']) . ' · '
                    . h($event['login_name'] ?? 'System') . ' · ' . h($event['action']) . '</p><p>'
                    . h($event['object_type']) . ' · ' . h($event['object_id'] ?? '') . '</p><pre>'
                    . h($event['details_json']) . '</pre></article></li>';
            }
            echo '</ul>';
        }
        echo '</details>';
    }
    $newInput = ($mediaBrowse || $error !== '') && ($_POST['action'] ?? null) === 'create-draft' ? $_POST : null;
    $newValue = static fn(string $key): string => is_string($newInput[$key] ?? null) ? $newInput[$key] : '';
    $newChild=null;
    if($newInput!==null && is_array($newInput['child_article']??null)){try{$newChild=splitChildArticleInput($newInput['child_article']);}catch(InvalidArgumentException){}}
    elseif(is_string($_GET['kind-von']??null) && preg_match('/\A[a-f0-9]{32}\z/D',$_GET['kind-von'])===1){
        $candidate=splitChildArticleLatest($database,$site['site_id'],$_GET['kind-von']);
        if($candidate!==null&&splitChildArticleEligible($candidate['role_key']))$newChild=['parent_content_id'=>$candidate['content_id'],'inherit_layout'=>true,'inherit_topics'=>true];
    }
    echo '<section id="neuer-entwurf" data-cms-tab="Neuer Entwurf"' . ($newInput !== null || $newChild!==null ? ' data-cms-tab-active' : '')
        . '><h2>Neuen Entwurf erstellen</h2><form method="post" action="admin.php#neuer-entwurf">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="create-draft">'
        . '<div class="cms-form-tabs" data-cms-tabs="Neuer Entwurf"><div data-cms-tab="Grunddaten">'
        . '<label for="content-role">Inhaltstyp</label><select id="content-role" name="role_key">';
    foreach ($contentRoles as $role) {
        echo '<option value="' . h($role) . '"' . (($newValue('role_key') === $role || ($newInput===null&&$newChild!==null&&$role==='post')) ? ' selected' : '') . '>' . h(splitContentTypeLabel($role)) . '</option>';
    }
    echo '</select>'
        . '<label for="title">Titel</label><input id="title" name="title" required maxlength="180" value="' . h($newValue('title')) . '">'
        . '<label for="slug">Adresse (optional)</label><input id="slug" name="slug" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="' . h($newValue('slug')) . '">'
        . '<label for="summary">Kurztext</label><textarea id="summary" name="summary" maxlength="500">' . h($newValue('summary')) . '</textarea>'
        . '<details'.($newChild!==null?' open':'').'><summary>Optional als Kindartikel anlegen</summary><p>Für Seiten, Beiträge, Kapitel und Projekte. Die Sprache eines neuen Kindartikels folgt zunächst dem Hauptartikel. Titel und Text bleiben unabhängig.</p>'
        . splitChildArticleChoiceFields('new-child',$newChild).'</details>'
        . '</div><div data-cms-tab="Inhalt"><label for="body-format">Textformat</label>'
        . '<select id="body-format" name="body_format"><option value="plain">Klartext</option>'
        . '<option value="structured"' . ($newValue('body_format') === 'structured' ? ' selected' : '') . '>Strukturierter Text</option></select>'
        . '<p>Strukturierter Text unterstützt unter anderem Überschriften und geprüfte Funktionsblöcke.</p>'
        . '<label for="body">Inhalt</label><textarea id="body" name="body" rows="12" maxlength="200000">' . h($newValue('body')) . '</textarea></div>'
        . '<div data-cms-tab="Zusatzangaben"' . ($mediaBrowse && $newInput !== null ? ' data-cms-tab-active' : '') . '>'
        . '<label for="new-event-date">Ereignisdatum für Chronikeinträge (z. B. 0860, um 860 oder JJJJ-MM-TT)</label>'
        . '<input id="new-event-date" name="event_date" maxlength="32" value="' . h($newValue('event_date')) . '">'
        . splitTopicSelect($availableTopics, is_array($newInput['topic_ids'] ?? null) ? $newInput['topic_ids'] : [], null);
    echo splitMediaPickerRender($database, $site['site_id'], $newInput,
        is_array($newInput['media_ids'] ?? null) ? $newInput['media_ids'] : [], 'new', $newValue('cover_media_id'));
    echo '</div></div><button type="submit">Entwurf speichern</button></form></section>';
    echo '<section id="inhalte" data-cms-tab="Inhalte"'
        . ($historyContentId === null && !is_array($editing) && $newInput === null && $newChild===null ? ' data-cms-tab-active' : '')
        . '><h2>Inhalte</h2><form method="get" action="admin.php#inhalte">'
        . '<label for="content-search">Titel, Adresse oder Legacy-ID suchen</label>'
        . '<input id="content-search" name="suche" maxlength="128" value="' . h($search) . '">'
        . '<label for="content-type-filter">Inhaltstyp</label><select id="content-type-filter" name="typ">'
        . '<option value="">Alle Typen</option>';
    foreach ($contentRoles as $role) {
        echo '<option value="' . h($role) . '"' . ($role === $roleFilter ? ' selected' : '') . '>'
            . h(splitContentTypeLabel($role)) . '</option>';
    }
    echo '</select>'
        . '<button type="submit">Suchen</button></form><p>' . $listing['total'] . ' Treffer · ' . count($items) . ' Einträge auf dieser Seite</p>';
    if ($items === []) {
        echo '<p>Keine Inhalte auf dieser Seite gefunden.</p>';
    } else {
        echo '<ul class="content-list" data-cms-server-paginated>';
        foreach ($items as $item) {
            echo '<li><article><div class="cms-content-title-with-thumb">'
                . splitOverviewThumbnailHtml($coverUrls[$item['version_id']] ?? null, $themePlaceholder)
                . '<h3>' . h($item['title']) . '</h3></div><p>'
                . h($item['slug']) . ' · ' . h(splitContentTypeLabel($item['role_key']))
                . ' · ' . (is_string($item['scheduled_at']) ? 'Geplant' : h($item['lifecycle'])) . ' · Version '
                . (int) $item['version_no'] . '</p>';
            if ($item['legacy_source_id'] !== null) {
                echo '<p>Legacy: ' . h($item['legacy_namespace']) . ' / '
                    . h($item['legacy_source_id']) . '</p>';
            }
            if ($user['role_key'] === 'admin') {
                echo '<p>Inhalts-ID: <code>' . h($item['content_id']) . '</code></p>';
            }
            if (in_array($item['lifecycle'], ['draft', 'published'], true)) {
                echo '<p><a href="admin.php?bearbeiten=' . rawurlencode($item['content_id']) . '">Fassung bearbeiten</a></p>';
                echo '<p><a href="admin.php?versionen=' . rawurlencode($item['content_id']) . '">Fassungsverlauf</a></p>';
            }
            if ($item['lifecycle'] === 'draft') {
                echo '<form method="post" action="admin.php" data-editor-publish><input type="hidden" name="csrf" value="'
                    . h(csrfToken()) . '"><input type="hidden" name="action" value="publish">'
                    . '<input type="hidden" name="content_id" value="' . h($item['content_id']) . '">'
                    . '<input type="hidden" name="version_no" value="' . (int) $item['version_no'] . '">'
                    . '<button type="submit">Veröffentlichen</button></form>';
            } elseif ($item['lifecycle'] === 'published' && !is_string($item['scheduled_at'])) {
                echo '<p><a href="index.php?seite=' . rawurlencode($item['slug']) . '">Öffentliche Seite anzeigen</a></p>';
            }
            echo '</article></li>';
        }
        echo '</ul>';
    }
    echo '<nav aria-label="Inhaltsseiten">';
    if ($listing['page'] > 1) {
        echo '<a href="admin.php?' . h(http_build_query(['suche' => $search, 'typ' => $roleFilter, 'seite' => $listing['page'] - 1]))
            . '#inhalte">Zurück</a> ';
    }
    echo 'Seite ' . $listing['page'] . ' von ' . $listing['pages'];
    if ($listing['page'] < $listing['pages']) {
        echo ' <a href="admin.php?' . h(http_build_query(['suche' => $search, 'typ' => $roleFilter, 'seite' => $listing['page'] + 1]))
            . '#inhalte">Weiter</a>';
    }
    echo '</nav>';
    echo '</section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

function splitSlug(string $title): string
{
    $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
    if (!is_string($transliterated)) {
        throw new InvalidArgumentException('Aus dem Titel konnte keine Adresse erstellt werden.');
    }

    $slug = strtolower($transliterated);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    if ($slug === '' || strlen($slug) > 100) {
        throw new InvalidArgumentException('Bitte geben Sie eine gültige Adresse ein.');
    }
    return $slug;
}

function splitTopicSelect(array $topics, array $selected, ?string $contentId): string
{
    $html = '<fieldset><legend>Themenzuordnung</legend><input type="hidden" name="topics_present" value="1">'
        . '<label for="topics-' . ($contentId === null ? 'new' : 'edit') . '">Themen (Mehrfachauswahl)</label>'
        . '<select id="topics-' . ($contentId === null ? 'new' : 'edit') . '" name="topic_ids[]" multiple size="4">';
    $available = [];
    foreach ($topics as $topic) {
        if ($topic['content_id'] === $contentId) {
            continue;
        }
        $available[$topic['content_id']] = true;
        $html .= '<option value="' . h($topic['content_id']) . '"'
            . (in_array($topic['content_id'], $selected, true) ? ' selected' : '') . '>' . h($topic['title']) . '</option>';
    }
    foreach ($selected as $id) {
        if (is_string($id) && !isset($available[$id]) && $id !== $contentId) {
            $html .= '<option value="' . h($id) . '" selected>Nicht mehr verfügbares Thema · ' . h($id) . '</option>';
        }
    }
    return $html . '</select><p>Die Zuordnung wird erst mit der Fassung veröffentlicht.</p></fieldset>';
}

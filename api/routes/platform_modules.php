<?php
// Platform modules: public pricing config/calculator, dynamic form builder, Personal Training, monthly BMI analytics and helpdesk workflow extensions.

require_once __DIR__ . '/../../includes/services/smtp.php';
require_once __DIR__ . '/../../includes/services/pt_finance.php';

function oxyfitPlatformNotify(PDO $db, string $instId, ?string $branchId, string $toEmail, string $toName, string $subject, string $contentHtml, string $category = 'platform', array $meta = []): void {
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return;
    try {
        dispatchAutomatedEmail([
            'institutionId' => $instId ?: 'inst_default',
            'branchId' => $branchId ?: oxyfitResolveDefaultBranchId($db, $instId ?: 'inst_default'),
            'category' => $category,
            'targetEmail' => $toEmail,
            'targetName' => $toName !== '' ? $toName : 'OxyFit User',
            'subject' => $subject,
            'subtitle' => $subject,
            'contentHtml' => $contentHtml,
            'triggeredBy' => 'platform_notification',
            'meta' => $meta,
        ]);
    } catch (Throwable $e) {
        error_log('[PlatformNotify] ' . $e->getMessage());
    }
}

function oxyfitPlatformCleanArray($value, int $depth = 0, int $maxDepth = 4, int $maxStr = 2000, int $maxItems = 100) {
    if ($depth > $maxDepth) return null;
    if (is_string($value)) {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = trim($value);
        if (function_exists('mb_substr')) $value = mb_substr($value, 0, $maxStr);
        else $value = substr($value, 0, $maxStr);
        return $value;
    }
    if (is_numeric($value) || is_bool($value) || $value === null) return $value;
    if (is_array($value)) {
        $out = [];
        $count = 0;
        foreach ($value as $k => $v) {
            if ($count >= $maxItems) break;
            $key = is_int($k) ? $k : (preg_replace('/[^A-Za-z0-9_.\-]/', '', (string)$k) ?: 'item');
            $out[$key] = oxyfitPlatformCleanArray($v, $depth + 1, $maxDepth, $maxStr, $maxItems);
            $count++;
        }
        return $out;
    }
    return null;
}

function oxyfitPlatformUserRole(array $user): string {
    return oxyfitScopeRoleKey($user + ['role' => 'staff']);
}

function oxyfitPlatformIsTenantWide(array $user): bool {
    $role = oxyfitPlatformUserRole($user);
    return in_array($role, ['root', 'admin', 'global_manager'], true);
}

function oxyfitPlatformCanAccessBranch(array $user, string $instId, ?string $branchId): bool {
    if (isRootUser($user)) return true;
    if ((string)($user['institutionId'] ?? 'inst_default') !== $instId) return false;
    if (oxyfitPlatformIsTenantWide($user)) return true;
    if ($branchId === null || trim($branchId) === '') return true;
    return getBranchAccessError($user, $branchId, $instId) === null;
}

function oxyfitPlatformResolveInstitutionId(PDO $db, array $user, $requested = null, bool $forWrite = false): string {
    if (isRootUser($user)) {
        $req = trim((string)($requested ?? ''));
        if ($req !== '') return $req;
        return $forWrite ? oxyfitDefaultInstitutionId() : '';
    }
    return (string)($user['institutionId'] ?? 'inst_default');
}

function oxyfitPlatformPublicConfig(PDO $db): array {
    $cfg = oxyfitGetPricingConfig($db);
    $payload = oxyfitPublicPricingPayload($cfg);
    $domain = oxyfitDomainConfig();
    $payload['contactEmail'] = $domain['enquiryEmail'] ?? $domain['contactEmail'];
    $payload['enquiryUrl'] = rtrim($domain['publicUrl'], '/') . '/contact';
    return $payload;
}

// ---------------------------------------------------------------------------
// Public Pricing + Quote
// ---------------------------------------------------------------------------
function oxyfitHandlePublicPricingRoutes(PDO $db, string $path, string $method): void {
    if ($path === '/public/pricing' && $method === 'GET') {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        jsonResponse(['success' => true, 'pricing' => oxyfitPlatformPublicConfig($db)]);
    }
    if ($path === '/public/pricing/quote' && $method === 'POST') {
        if (!checkRateLimit('public_pricing_quote:' . getClientIp(), 90, 300)) {
            jsonError('Too many quote calculations. Please wait a moment and try again.', 429);
        }
        $body = getJsonBody();
        $cfg = oxyfitGetPricingConfig($db);
        $branches = $body['branches'] ?? null;
        if ($branches === null || $branches === '') jsonError('Please enter the number of branches.', 400);
        $cycle = (string)($body['billingCycle'] ?? ($body['cycle'] ?? ''));
        $res = oxyfitComputePricingQuote($cfg, $branches, $cycle, [
            'planId' => (string)($body['planId'] ?? ($body['plan'] ?? '')),
            'packageId' => (string)($body['packageId'] ?? ($body['package'] ?? '')),
            'addons' => is_array($body['addons'] ?? null) ? $body['addons'] : [],
            'discountCode' => (string)($body['discountCode'] ?? ($body['promoCode'] ?? '')),
        ]);
        if (empty($res['success'])) {
            jsonError($res['error'] ?? 'Unable to calculate a quote.', 400);
        }
        // Server recomputes every figure; client-supplied totals are ignored by design.
        jsonResponse(['success' => true, 'quote' => $res['quote']]);
    }
}

// ---------------------------------------------------------------------------
// Dynamic Form Builder
// ---------------------------------------------------------------------------
function oxyfitFormTypes(): array {
    return ['text', 'textarea', 'email', 'phone', 'number', 'date', 'time', 'datetime', 'dropdown', 'multiselect', 'radio', 'checkboxes', 'file', 'image', 'url', 'address', 'section', 'heading', 'description', 'page_break', 'rating', 'scale', 'yes_no', 'consent', 'terms', 'signature'];
}

/** Layout-only field types: never validated or stored as answers. */
function oxyfitFormDisplayTypes(): array {
    return ['section', 'heading', 'description', 'page_break'];
}

function oxyfitFormPurposes(): array {
    return ['general', 'enquiry', 'membership_registration', 'feedback', 'pt_assessment', 'staff_onboarding', 'custom_workflow'];
}

/** Answer keys a field can map to, so integrations never guess from labels. */
function oxyfitFormMapTargets(): array {
    return ['name', 'first_name', 'last_name', 'email', 'phone', 'dob', 'gender', 'address', 'city', 'plan', 'interest', 'notes'];
}

function oxyfitFormCleanSettings($raw): array {
    $settings = oxyfitPlatformCleanArray(is_array($raw) ? $raw : [], 0, 2, 500, 30);
    $purpose = strtolower(trim((string)($settings['purpose'] ?? 'general')));
    $settings['purpose'] = in_array($purpose, oxyfitFormPurposes(), true) ? $purpose : 'general';
    if ($settings['purpose'] === 'enquiry') $settings['createCrmLead'] = true;
    return $settings;
}

/** Collects mapped answers (explicit mapTo first, then type-based fallbacks). */
function oxyfitFormMappedValues(array $form, array $clean): array {
    $out = [];
    foreach ($form['fields'] ?? [] as $f) {
        $key = (string)($f['mapTo'] ?? '');
        $v = $clean[$f['id']] ?? null;
        if ($key === '' || $v === null || $v === '' || $v === []) continue;
        if (is_array($v)) $v = implode(', ', array_map(static fn($x) => is_scalar($x) ? (string)$x : '', $v));
        if (!isset($out[$key])) $out[$key] = trim((string)$v);
    }
    foreach ($form['fields'] ?? [] as $f) {
        $v = $clean[$f['id']] ?? null;
        if (!is_string($v) || $v === '') continue;
        $t = (string)($f['type'] ?? '');
        if ($t === 'email' && empty($out['email'])) $out['email'] = $v;
        if ($t === 'phone' && empty($out['phone'])) $out['phone'] = $v;
    }
    if (empty($out['name']) && (!empty($out['first_name']) || !empty($out['last_name']))) {
        $out['name'] = trim(($out['first_name'] ?? '') . ' ' . ($out['last_name'] ?? ''));
    }
    return $out;
}

function oxyfitFormCan(array $user, string $action): bool {
    $role = oxyfitPlatformUserRole($user);
    if ($role === 'root') return true;
    if (in_array($role, ['admin', 'global_manager'], true)) return true;
    if (hasPermission($user, 'forms', $action) || hasPermission($user, 'forms', 'manage')) return true;
    return false;
}

function oxyfitFormRequireAction(string $action): array {
    $user = requireAuth();
    if (!oxyfitFormCan($user, $action)) {
        logAudit('forms', 'permission_denied', 'dynamic_form', '', "Denied '{$action}' on form builder for {$user['username']} ({$user['role']}).", [], $user);
        jsonError('403 Forbidden. Form builder access requires explicit permission.', 403);
    }
    return $user;
}

function oxyfitFormSlug(string $raw, string $fallback = 'form'): string {
    $slug = strtolower(trim($raw));
    $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug) ?? '';
    $slug = trim(preg_replace('/-+/', '-', $slug) ?? '', '-');
    if ($slug === '') $slug = $fallback . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    return substr($slug, 0, 100);
}

function oxyfitFormUniqueSlug(PDO $db, string $base, string $excludeId = ''): string {
    $slug = oxyfitFormSlug($base, 'form');
    $try = $slug;
    $i = 2;
    while (true) {
        $stmt = $db->prepare("SELECT id FROM dynamic_forms WHERE slug = ? LIMIT 1");
        $stmt->execute([$try]);
        $existing = $stmt->fetchColumn();
        if (!$existing || (string)$existing === $excludeId) return $try;
        $try = substr($slug, 0, 90) . '-' . $i;
        $i++;
        if ($i > 200) return $slug . '-' . bin2hex(random_bytes(3));
    }
}

/**
 * Turns a form response into a CRM enquiry (or a timeline entry on the matching open enquiry).
 * Never blocks the submission: failures are logged and reported as null.
 */
function oxyfitFormCreateCrmLead(PDO $db, array $form, array $clean, string $subId, string $instId, ?string $branchId, string $name, string $email): ?array {
    require_once __DIR__ . '/../../includes/services/crm.php';
    $mapped = oxyfitFormMappedValues($form, $clean);
    $phone = (string)($mapped['phone'] ?? '');
    $interest = (string)($mapped['interest'] ?? ($mapped['plan'] ?? ''));
    if ($interest === '') {
        foreach ($form['fields'] as $f) {
            $v = $clean[$f['id']] ?? null;
            if (is_string($v) && $v !== '' && in_array($f['type'] ?? '', ['dropdown', 'radio'], true) && preg_match('/interest|plan|programme|program|service/i', (string)($f['label'] ?? ''))) { $interest = $v; break; }
        }
    }
    if (!empty($mapped['name'])) $name = (string)$mapped['name'];
    if ($email === '' && !empty($mapped['email'])) $email = (string)$mapped['email'];
    if ($name === '') $name = $email !== '' ? $email : $phone;
    if ($name === '' || ($phone === '' && $email === '')) return null;
    $actor = ['id' => 'system', 'name' => 'Form: ' . ($form['title'] ?? 'Online form'), 'role' => 'system', 'institutionId' => $instId];
    try {
        $lead = createEnquiry($db, [
            'institutionId' => $instId,
            'branchId' => $branchId ?? '',
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'source' => 'website_form',
            'interest' => $interest,
            'notes' => 'Created from form "' . ($form['title'] ?? '') . '".',
            'formSubmissionId' => $subId,
        ], $actor);
        $leadId = is_array($lead) ? (string)($lead['id'] ?? '') : '';
        $db->prepare("UPDATE dynamic_form_submission_events SET note = ? WHERE submissionId = ? AND action = 'submitted'")
            ->execute(['Response submitted; CRM enquiry ' . (is_array($lead) ? ($lead['enquiryId'] ?? $leadId) : '') . ' created', $subId]);
        return ['id' => $leadId, 'created' => true];
    } catch (EnquiryDuplicateException $e) {
        $existing = $e->duplicates[0] ?? null;
        if (!$existing || empty($existing['id'])) return null;
        try {
            $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, channel, actorId, actorName, actorRole, metaJson, createdAt) VALUES (?, ?, ?, ?, 'form_submitted', ?, ?, 'web', 'system', ?, 'system', ?, ?)")
                ->execute([generateUuid('act'), $existing['id'], $instId, $existing['branchId'] ?? $branchId, 'Form response received', 'Submitted form "' . ($form['title'] ?? '') . '".', $actor['name'], json_encode(['formId' => $form['id'], 'submissionId' => $subId]), gmdate('c')]);
        } catch (Throwable $ignored) {}
        return ['id' => (string)$existing['id'], 'created' => false];
    } catch (Throwable $e) {
        error_log('[FormCrmLead] ' . $e->getMessage());
        return null;
    }
}

/**
 * Routes a saved submission into its workflow according to the form purpose.
 * Never activates memberships or payments: registrations become pending applications for staff review.
 */
function oxyfitFormApplyPurpose(PDO $db, array $form, array $clean, string $subId, string $instId, ?string $branchId, ?array $user, string $name, string $email): ?array {
    $purpose = (string)($form['settings']['purpose'] ?? 'general');
    $mapped = oxyfitFormMappedValues($form, $clean);
    $now = date('c');
    try {
        if ($purpose === 'membership_registration') {
            // Admission intake is exclusive to Karate / Martial Arts tenants; other
            // categories keep the dynamic form response + CRM lead without creating
            // pending admission records.
            if (empty(oxyfitGetModuleGateStatus($db, 'admissions', $instId)['enabled'])) {
                return null;
            }
            $fullName = trim((string)($mapped['name'] ?? '')) ?: $name;
            $mail = (string)($mapped['email'] ?? '') ?: $email;
            $phone = (string)($mapped['phone'] ?? '');
            if ($fullName === '' || ($mail === '' && $phone === '')) return null;
            $parts = preg_split('/\s+/', $fullName, 3) ?: [$fullName];
            $first = (string)($mapped['first_name'] ?? '') ?: $parts[0];
            $last = (string)($mapped['last_name'] ?? '') ?: (count($parts) > 1 ? (string)end($parts) : '');
            $branch = $branchId ?: (string)($form['branchId'] ?? '') ?: 'HQ';
            if ($branch === 'all') $branch = 'HQ';
            $appId = function_exists('generateAdmissionId') ? generateAdmissionId($branch, $instId) : ('ADM' . strtoupper(bin2hex(random_bytes(4))));
            $id = 'padm_' . bin2hex(random_bytes(6));
            $db->prepare("INSERT INTO pending_admissions (id, institutionId, formId, applicationId, name, firstName, lastName, email, phone, branchId, membershipPlan, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)")
                ->execute([$id, $instId, $form['id'], $appId, $fullName, $first, $last, $mail ?: null, $phone ?: null, $branch, (string)($mapped['plan'] ?? '') ?: 'Monthly', $now, $now]);
            foreach (['dob' => 'dob', 'gender' => 'gender', 'address' => 'address', 'city' => 'city'] as $k => $col) {
                if (!empty($mapped[$k])) { try { $db->prepare("UPDATE pending_admissions SET {$col} = ? WHERE id = ?")->execute([$mapped[$k], $id]); } catch (Throwable $ignored) {} }
            }
            return ['type' => 'pending_admission', 'id' => $appId];
        }
        if ($purpose === 'pt_assessment' && $user) {
            $memberId = (string)($user['linkedStudentId'] ?? '');
            if ($memberId === '') return ['type' => 'user', 'id' => (string)($user['id'] ?? '')];
            $a = $db->prepare("SELECT * FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND status = 'active' ORDER BY startDate DESC LIMIT 1");
            $a->execute([$instId, $memberId]);
            $asg = $a->fetch(PDO::FETCH_ASSOC);
            if (!$asg) return ['type' => 'member', 'id' => $memberId];
            $p = $db->prepare("SELECT id, assessmentsJson FROM pt_member_profiles WHERE institutionId = ? AND assignmentId = ? LIMIT 1");
            $p->execute([$instId, $asg['id']]);
            $prof = $p->fetch(PDO::FETCH_ASSOC);
            $entry = ['source' => 'form', 'formId' => $form['id'], 'formTitle' => $form['title'] ?? '', 'submissionId' => $subId, 'submittedAt' => $now];
            if ($prof) {
                $list = json_decode((string)($prof['assessmentsJson'] ?? '[]'), true);
                $list = is_array($list) ? $list : [];
                $list[] = $entry;
                $db->prepare("UPDATE pt_member_profiles SET assessmentsJson = ?, updatedAt = ?, updatedBy = ? WHERE id = ?")->execute([json_encode($list), $now, (string)($user['id'] ?? ''), $prof['id']]);
            } else {
                $db->prepare("INSERT INTO pt_member_profiles (id, institutionId, branchId, assignmentId, memberId, trainerId, assessmentsJson, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([generateUuid('ptprof'), $instId, $asg['branchId'] ?? $branchId, $asg['id'], $memberId, $asg['trainerId'], json_encode([$entry]), (string)($user['id'] ?? ''), $now, $now]);
            }
            return ['type' => 'pt_assignment', 'id' => (string)$asg['id']];
        }
        if ($purpose === 'staff_onboarding' && $user) {
            logAudit('forms', 'staff_onboarding_submitted', 'user', (string)($user['id'] ?? ''), "Staff onboarding form '{$form['title']}' submitted.", ['formId' => $form['id'], 'submissionId' => $subId], $user, $instId, $branchId);
            return ['type' => 'user', 'id' => (string)($user['id'] ?? '')];
        }
    } catch (Throwable $e) {
        error_log('[FormPurpose] ' . $e->getMessage());
    }
    return null;
}

function oxyfitFormCleanOptions($raw): array {
    $out = [];
    if (!is_array($raw)) return $out;
    foreach ($raw as $opt) {
        if (is_array($opt)) {
            $label = oxyfitSafeText($opt['label'] ?? ($opt['value'] ?? ''), 120);
            $value = oxyfitSafeText($opt['value'] ?? ($opt['label'] ?? ''), 120);
        } else {
            $label = oxyfitSafeText((string)$opt, 120);
            $value = $label;
        }
        if ($value === '' && $label === '') continue;
        if ($value === '') $value = $label;
        $out[] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
        if (count($out) >= 100) break;
    }
    return $out;
}

function oxyfitNormalizeFormSchema($raw, array &$errors = []): array {
    $fieldsIn = is_array($raw) ? $raw : [];
    $fields = [];
    $seenIds = [];
    $allowed = oxyfitFormTypes();
    $pageCount = 1;
    $idx = 0;
    $byBreaks = false;
    foreach ($fieldsIn as $probe) {
        if (is_array($probe) && strtolower((string)($probe['type'] ?? '')) === 'page_break') { $byBreaks = true; break; }
    }
    $breakPage = 1;
    $currentSection = '';
    foreach ($fieldsIn as $f) {
        $idx++;
        if (!is_array($f)) continue;
        $type = strtolower(trim((string)($f['type'] ?? 'text')));
        if (!in_array($type, $allowed, true)) {
            $errors[] = "Field #{$idx} has an unsupported type '{$type}'.";
            continue;
        }
        $id = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($f['id'] ?? '')) ?? '';
        if ($id === '' || strlen($id) > 60) {
            $id = 'f_' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        if (isset($seenIds[$id])) $id .= '_' . $idx;
        $seenIds[$id] = true;
        $label = oxyfitSafeText($f['label'] ?? '', 200);
        if ($label === '') $label = ucfirst(str_replace('_', ' ', $type));
        $field = [
            'id' => $id,
            'type' => $type,
            'label' => $label,
            'required' => filter_var($f['required'] ?? false, FILTER_VALIDATE_BOOLEAN) === true,
            'description' => oxyfitSafeText($f['description'] ?? ($f['helpText'] ?? ''), 500),
            'placeholder' => oxyfitSafeText($f['placeholder'] ?? '', 160),
            'defaultValue' => oxyfitSafeText($f['defaultValue'] ?? '', 500),
            'options' => in_array($type, ['dropdown', 'multiselect', 'radio', 'checkboxes'], true) ? oxyfitFormCleanOptions($f['options'] ?? []) : [],
            'page' => max(1, min(50, (int)($f['page'] ?? 1))),
            'width' => in_array(($f['width'] ?? 'full'), ['full', 'half', 'third'], true) ? (string)$f['width'] : 'full',
        ];
        if ($type === 'page_break') {
            $breakPage = min(50, $breakPage + 1);
            $currentSection = $id;
        }
        if ($byBreaks) $field['page'] = $breakPage;
        if ($type === 'section') $currentSection = $id;
        elseif ($type !== 'page_break' && $currentSection !== '') $field['sectionId'] = $currentSection;
        $mapTo = strtolower(trim((string)($f['mapTo'] ?? '')));
        if ($mapTo !== '' && in_array($mapTo, oxyfitFormMapTargets(), true) && !in_array($type, oxyfitFormDisplayTypes(), true)) $field['mapTo'] = $mapTo;
        if ($type === 'consent') $field['consentText'] = oxyfitSafeText($f['consentText'] ?? '', 1000);
        $pageCount = max($pageCount, $field['page']);
        $validationIn = is_array($f['validation'] ?? null) ? $f['validation'] : [];
        $validation = [];
        foreach (['min', 'max'] as $k) {
            if (isset($validationIn[$k]) && is_numeric($validationIn[$k])) $validation[$k] = (float)$validationIn[$k];
        }
        if (!empty($validationIn['maxLength']) && is_numeric($validationIn['maxLength'])) {
            $validation['maxLength'] = max(1, min(10000, (int)$validationIn['maxLength']));
        }
        if (!empty($validationIn['pattern']) && is_string($validationIn['pattern']) && strlen($validationIn['pattern']) <= 200) {
            $validation['pattern'] = $validationIn['pattern'];
        }
        if ($type === 'rating') {
            $validation['max'] = isset($validation['max']) && $validation['max'] >= 1 && $validation['max'] <= 10 ? (int)$validation['max'] : 5;
        }
        if ($type === 'scale') {
            $validation['min'] = isset($validation['min']) && in_array((int)$validation['min'], [0, 1], true) ? (int)$validation['min'] : 1;
            $validation['max'] = isset($validation['max']) && $validation['max'] >= 2 && $validation['max'] <= 10 ? (int)$validation['max'] : 5;
            $field['minLabel'] = oxyfitSafeText($f['minLabel'] ?? '', 60);
            $field['maxLabel'] = oxyfitSafeText($f['maxLabel'] ?? '', 60);
        }
        if (in_array($type, ['file', 'image'], true)) {
            $validation['maxSizeMb'] = isset($validationIn['maxSizeMb']) && is_numeric($validationIn['maxSizeMb']) ? max(1, min(5, (int)$validationIn['maxSizeMb'])) : 5;
            $field['accept'] = oxyfitSafeText($f['accept'] ?? '', 160);
        }
        $field['validation'] = $validation;
        $condIn = is_array($f['conditional'] ?? ($f['visibility'] ?? null)) ? ($f['conditional'] ?? $f['visibility']) : null;
        if ($condIn && !empty($condIn['fieldId'])) {
            $op = (string)($condIn['operator'] ?? 'equals');
            if (!in_array($op, ['equals', 'not_equals', 'contains', 'not_empty', 'is_empty', 'gt', 'lt'], true)) $op = 'equals';
            $field['conditional'] = [
                'fieldId' => preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$condIn['fieldId']),
                'operator' => $op,
                'value' => oxyfitPlatformCleanArray($condIn['value'] ?? '', 0, 1, 500),
            ];
        }
        if (!empty($f['repeatable'])) {
            $field['repeatable'] = true;
            $field['minRepeats'] = max(1, min(20, (int)($f['minRepeats'] ?? 1)));
            $field['maxRepeats'] = max($field['minRepeats'], min(50, (int)($f['maxRepeats'] ?? 10)));
        }
        if ($type === 'terms') {
            $field['termsLabel'] = oxyfitSafeText($f['termsLabel'] ?? ($f['label'] ?? 'I accept the terms'), 300);
        }
        if (in_array($type, ['dropdown', 'multiselect', 'radio', 'checkboxes'], true) && empty($field['options'])) {
            $errors[] = "Field '{$label}' requires at least one option.";
        }
        $fields[] = $field;
        if (count($fields) >= 200) {
            $errors[] = 'A form can contain at most 200 fields.';
            break;
        }
    }
    if (empty($fields)) {
        $errors[] = 'Add at least one field to the form.';
    }
    $hasInput = false;
    foreach ($fields as $f) {
        if (!in_array($f['type'], oxyfitFormDisplayTypes(), true)) { $hasInput = true; break; }
    }
    if ($fields && !$hasInput) $errors[] = 'A form needs at least one input field (not only headings or descriptions).';
    $ids = array_column($fields, 'id');
    foreach ($fields as $f) {
        if (!empty($f['conditional']['fieldId']) && !in_array($f['conditional']['fieldId'], $ids, true)) {
            $errors[] = "Field '{$f['label']}' has a condition on a question that does not exist.";
        }
    }
    return ['fields' => $fields, 'pageCount' => $pageCount];
}

function oxyfitFormRowToDto(array $row, bool $withSchema = true): array {
    $schema = json_decode((string)($row['schemaJson'] ?? ($row['fieldsJson'] ?? '')), true);
    if (!is_array($schema)) {
        $schema = ['fields' => json_decode((string)($row['fieldsJson'] ?? '[]'), true) ?: [], 'pageCount' => 1];
    } elseif (!isset($schema['fields']) && array_is_list($schema)) {
        $pages = array_map(static fn($f) => is_array($f) ? (int)($f['page'] ?? 1) : 1, $schema);
        $schema = ['fields' => $schema, 'pageCount' => max(1, ...($pages ?: [1]))];
    }
    $out = [
        'id' => $row['id'],
        'institutionId' => $row['institutionId'],
        'branchId' => $row['branchId'],
        'title' => $row['title'],
        'description' => $row['description'] ?? '',
        'slug' => $row['slug'],
        'status' => $row['status'],
        'version' => (int)($row['version'] ?? 1),
        'accessMode' => $row['accessMode'] ?? 'internal',
        'requireAuth' => (int)($row['requireAuth'] ?? 1) === 1,
        'allowPublic' => (int)($row['allowPublic'] ?? 0) === 1,
        'submitMessage' => $row['submitMessage'] ?? '',
        'notifyEmail' => $row['notifyEmail'] ?? '',
        'settings' => json_decode((string)($row['settingsJson'] ?? ''), true) ?: [],
        'allowedRoles' => json_decode((string)($row['allowedRolesJson'] ?? '[]'), true) ?: [],
        'createdBy' => $row['createdBy'] ?? '',
        'createdAt' => $row['createdAt'] ?? '',
        'updatedAt' => $row['updatedAt'] ?? '',
        'publishedAt' => $row['publishedAt'] ?? null,
        'startsAt' => $row['startsAt'] ?? null,
        'endsAt' => $row['endsAt'] ?? null,
        'timezone' => $row['timezone'] ?? 'UTC',
        'maxSubmissions' => (int)($row['maxSubmissions'] ?? 0),
        'onePerMember' => (int)($row['onePerMember'] ?? 0) === 1,
        'closedAt' => $row['closedAt'] ?? null,
        'closedReason' => $row['closedReason'] ?? null,
        'theme' => json_decode((string)($row['themeJson'] ?? ''), true) ?: [],
    ];
    if ($withSchema) {
        $out['fields'] = $schema['fields'] ?? [];
        $out['pageCount'] = (int)($schema['pageCount'] ?? 1);
    }
    return $out;
}

function oxyfitFormParseDateTimeInTz(string $value, string $tz): ?DateTimeImmutable {
    $value = trim($value);
    if ($value === '') return null;
    try {
        $zone = new DateTimeZone($tz !== '' ? $tz : 'UTC');
    } catch (Throwable $e) {
        $zone = new DateTimeZone('UTC');
    }
    try {
        // Strings with an explicit offset/Z are absolute instants; strings without are local to the form timezone.
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value)) {
            $dt = new DateTimeImmutable($value);
        } else {
            $dt = new DateTimeImmutable($value, $zone);
        }
        return $dt->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        return null;
    }
}

function oxyfitFormNormalizeScheduleFields(array $body, ?array $row, array &$errors): array {
    $row = $row ?: [];
    $tz = array_key_exists('timezone', $body) ? trim((string)$body['timezone']) : (string)($row['timezone'] ?? 'UTC');
    if ($tz === '') $tz = 'UTC';
    if (strlen($tz) > 64) $errors[] = 'Timezone identifier is too long.';
    try { new DateTimeZone($tz); } catch (Throwable $e) { $errors[] = 'Invalid timezone identifier.'; $tz = 'UTC'; }
    $startsAt = array_key_exists('startsAt', $body) ? trim((string)($body['startsAt'] ?? '')) : trim((string)($row['startsAt'] ?? ''));
    $endsAt = array_key_exists('endsAt', $body) ? trim((string)($body['endsAt'] ?? '')) : trim((string)($row['endsAt'] ?? ''));
    $startDt = null; $endDt = null;
    if ($startsAt !== '') {
        if (strlen($startsAt) > 100) $errors[] = 'Start date/time is too long.';
        $startDt = oxyfitFormParseDateTimeInTz($startsAt, $tz);
        if (!$startDt) $errors[] = 'Start date/time is invalid. Use an ISO date and time.';
    }
    if ($endsAt !== '') {
        if (strlen($endsAt) > 100) $errors[] = 'End date/time is too long.';
        $endDt = oxyfitFormParseDateTimeInTz($endsAt, $tz);
        if (!$endDt) $errors[] = 'End date/time is invalid. Use an ISO date and time.';
    }
    if ($startDt && $endDt && $endDt <= $startDt) $errors[] = 'End date/time must be after the start date/time.';
    $maxSubmissions = array_key_exists('maxSubmissions', $body) ? (int)$body['maxSubmissions'] : (int)($row['maxSubmissions'] ?? 0);
    if ($maxSubmissions < 0 || $maxSubmissions > 1000000) $errors[] = 'Maximum submissions must be between 0 and 1,000,000 (0 = unlimited).';
    $onePerMember = array_key_exists('onePerMember', $body)
        ? filter_var($body['onePerMember'], FILTER_VALIDATE_BOOLEAN) === true
        : ((int)($row['onePerMember'] ?? 0) === 1);
    $themeRaw = array_key_exists('theme', $body) && is_array($body['theme'])
        ? oxyfitPlatformCleanArray($body['theme'], 0, 2, 120, 20)
        : (json_decode((string)($row['themeJson'] ?? ''), true) ?: []);
    $theme = [];
    if (is_array($themeRaw)) {
        foreach (['primaryColor', 'secondaryColor', 'backgroundColor', 'textColor', 'fontFamily', 'logoUrl', 'coverImageUrl', 'layout'] as $tk) {
            if (isset($themeRaw[$tk]) && is_scalar($themeRaw[$tk])) {
                $tv = trim((string)$themeRaw[$tk]);
                if (in_array($tk, ['primaryColor', 'secondaryColor', 'backgroundColor', 'textColor'], true)) {
                    if ($tv === '' || preg_match('/^#[0-9A-Fa-f]{3,8}$/', $tv)) $theme[$tk] = $tv;
                } elseif (in_array($tk, ['logoUrl', 'coverImageUrl'], true)) {
                    if ($tv === '' || preg_match('#^https?://#i', $tv)) $theme[$tk] = $tv;
                } else {
                    $theme[$tk] = oxyfitSafeText($tv, 80);
                }
            }
        }
    }
    return [
        'startsAt' => $startsAt !== '' ? $startsAt : null,
        'endsAt' => $endsAt !== '' ? $endsAt : null,
        'timezone' => $tz,
        'maxSubmissions' => max(0, min(1000000, $maxSubmissions)),
        'onePerMember' => $onePerMember ? 1 : 0,
        'themeJson' => json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}

function oxyfitFormAvailabilityCheck(PDO $db, array $row, bool $autoClose = true): array {
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $tz = (string)($row['timezone'] ?? 'UTC');
    $reason = trim((string)($row['closedReason'] ?? ''));
    $closedAt = trim((string)($row['closedAt'] ?? ''));
    if ($closedAt !== '' || $reason !== '') {
        $msg = 'This form has been closed and is no longer accepting responses.';
        if ($reason === 'expired') $msg = 'This form has expired and is no longer accepting responses.';
        elseif ($reason === 'max_submissions') $msg = 'This form has reached its maximum number of responses and is now closed.';
        return ['available' => false, 'code' => 'closed', 'reason' => $reason ?: 'closed', 'message' => $msg, 'httpStatus' => 410];
    }
    $startsAt = trim((string)($row['startsAt'] ?? ''));
    if ($startsAt !== '') {
        $startDt = oxyfitFormParseDateTimeInTz($startsAt, $tz);
        if ($startDt && $now < $startDt) {
            return ['available' => false, 'code' => 'not_started', 'reason' => 'not_started', 'message' => 'This form is not open yet. It opens on ' . $startDt->format('Y-m-d H:i') . ' UTC.', 'httpStatus' => 403];
        }
    }
    $endsAt = trim((string)($row['endsAt'] ?? ''));
    if ($endsAt !== '') {
        $endDt = oxyfitFormParseDateTimeInTz($endsAt, $tz);
        if ($endDt && $now > $endDt) {
            if ($autoClose) {
                try {
                    $db->prepare("UPDATE dynamic_forms SET closedAt = ?, closedReason = 'expired', updatedAt = ? WHERE id = ? AND (closedAt IS NULL OR closedAt = '')")
                        ->execute([$now->format('c'), $now->format('c'), $row['id']]);
                } catch (Throwable $e) {}
            }
            return ['available' => false, 'code' => 'expired', 'reason' => 'expired', 'message' => 'This form has expired and is no longer accepting responses.', 'httpStatus' => 410];
        }
    }
    $max = (int)($row['maxSubmissions'] ?? 0);
    if ($max > 0) {
        try {
            $cStmt = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE formId = ?");
            $cStmt->execute([$row['id']]);
            $count = (int)$cStmt->fetchColumn();
            if ($count >= $max) {
                if ($autoClose) {
                    try {
                        $db->prepare("UPDATE dynamic_forms SET closedAt = ?, closedReason = 'max_submissions', updatedAt = ? WHERE id = ? AND (closedAt IS NULL OR closedAt = '')")
                            ->execute([$now->format('c'), $now->format('c'), $row['id']]);
                    } catch (Throwable $e) {}
                }
                return ['available' => false, 'code' => 'max_submissions', 'reason' => 'max_submissions', 'message' => 'This form has reached its maximum number of responses and is now closed.', 'httpStatus' => 410];
            }
        } catch (Throwable $e) {}
    }
    return ['available' => true, 'code' => 'open', 'reason' => '', 'message' => '', 'httpStatus' => 200];
}

function oxyfitFormPublicDto(array $form): array {
    $fields = [];
    foreach (($form['fields'] ?? []) as $f) {
        if (!is_array($f)) continue;
        $fields[] = [
            'id' => $f['id'],
            'type' => $f['type'],
            'label' => $f['label'],
            'required' => !empty($f['required']),
            'description' => $f['description'] ?? '',
            'placeholder' => $f['placeholder'] ?? '',
            'defaultValue' => $f['defaultValue'] ?? '',
            'options' => $f['options'] ?? [],
            'page' => $f['page'] ?? 1,
            'width' => $f['width'] ?? 'full',
            'validation' => $f['validation'] ?? [],
            'conditional' => $f['conditional'] ?? null,
            'accept' => $f['accept'] ?? '',
            'repeatable' => !empty($f['repeatable']),
            'minRepeats' => !empty($f['repeatable']) ? (int)($f['minRepeats'] ?? 1) : 1,
            'maxRepeats' => !empty($f['repeatable']) ? (int)($f['maxRepeats'] ?? 10) : 1,
            'termsLabel' => $f['termsLabel'] ?? '',
            'consentText' => $f['consentText'] ?? '',
            'sectionId' => $f['sectionId'] ?? '',
            'minLabel' => $f['minLabel'] ?? '',
            'maxLabel' => $f['maxLabel'] ?? '',
        ];
    }
    return [
        'id' => $form['id'],
        'slug' => $form['slug'],
        'title' => $form['title'],
        'description' => $form['description'],
        'status' => $form['status'],
        'version' => $form['version'],
        'requireAuth' => $form['requireAuth'],
        'allowPublic' => $form['allowPublic'],
        'accessMode' => $form['accessMode'],
        'submitMessage' => $form['submitMessage'],
        'settings' => $form['settings'],
        'pageCount' => $form['pageCount'],
        'startsAt' => $form['startsAt'] ?? null,
        'endsAt' => $form['endsAt'] ?? null,
        'timezone' => $form['timezone'] ?? 'UTC',
        'maxSubmissions' => $form['maxSubmissions'] ?? 0,
        'onePerMember' => !empty($form['onePerMember']),
        'closedAt' => $form['closedAt'] ?? null,
        'closedReason' => $form['closedReason'] ?? null,
        'theme' => $form['theme'] ?? [],
        'fields' => $fields,
    ];
}

/** A field is shown when its own condition and its section's condition both hold. */
function oxyfitFormFieldVisibleInSchema(array $field, array $data, array $byId): bool {
    if (!oxyfitFormFieldVisible($field, $data)) return false;
    $sec = (string)($field['sectionId'] ?? '');
    if ($sec !== '' && isset($byId[$sec]) && !oxyfitFormFieldVisible($byId[$sec], $data)) return false;
    $dep = (string)($field['conditional']['fieldId'] ?? '');
    if ($dep !== '' && isset($byId[$dep]) && $dep !== $field['id'] && !empty($byId[$dep]['sectionId']) && isset($byId[$byId[$dep]['sectionId']]) && !oxyfitFormFieldVisible($byId[$byId[$dep]['sectionId']], $data)) return false;
    return true;
}

function oxyfitFormFieldVisible(array $field, array $data): bool {
    $cond = $field['conditional'] ?? null;
    if (!is_array($cond) || empty($cond['fieldId'])) return true;
    $other = $data[$cond['fieldId']] ?? '';
    if (is_array($other)) $other = implode(',', array_map('strval', $other));
    $op = $cond['operator'] ?? 'equals';
    $expected = $cond['value'] ?? '';
    switch ($op) {
        case 'not_empty': return trim((string)$other) !== '';
        case 'is_empty': return trim((string)$other) === '';
        case 'not_equals': return (string)$other !== (string)$expected;
        case 'contains': return is_string($other) && strpos($other, (string)$expected) !== false;
        case 'gt': return is_numeric($other) && is_numeric($expected) && (float)$other > (float)$expected;
        case 'lt': return is_numeric($other) && is_numeric($expected) && (float)$other < (float)$expected;
        case 'equals':
        default:
            return (string)$other === (string)$expected;
    }
}

function oxyfitFormStoreUpload(string $formId, array $check, string $originalName): array {
    $mimeExt = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];
    $data = (string)($check['data'] ?? '');
    if (preg_match('#^https?://#i', $data)) {
        return ['url' => $data, 'name' => oxyfitSafeText($originalName, 160), 'mime' => (string)($check['mime'] ?? 'application/octet-stream'), 'size' => 0, 'sha256' => hash('sha256', $data)];
    }
    $mime = (string)($check['mime'] ?? 'application/octet-stream');
    $ext = $mimeExt[$mime] ?? 'bin';
    $safeForm = preg_replace('/[^A-Za-z0-9_\-]/', '', $formId) ?: 'form';
    $storedName = 'f_' . bin2hex(random_bytes(12)) . '.' . $ext;
    $dir = dirname(__DIR__, 2) . '/uploads/forms/' . $safeForm;
    @mkdir($dir, 0755, true);
    $raw = base64_decode(substr($data, strpos($data, ',') !== false ? strpos($data, ',') + 1 : 0), true);
    if ($raw === false) return [];
    $written = @file_put_contents($dir . '/' . $storedName, $raw);
    if ($written === false) return [];
    return [
        'name' => oxyfitSafeText($originalName, 160) ?: $storedName,
        'storedName' => $safeForm . '/' . $storedName,
        'mime' => $mime,
        'size' => strlen($raw),
        'sha256' => hash('sha256', $raw),
    ];
}

/**
 * Normalise a submission payload for duplicate detection, replacing volatile
 * server-generated upload paths with the stable content hash.
 */
function oxyfitFormDedupeCanonical($value) {
    if (is_array($value)) {
        if (isset($value['storedName']) || isset($value['url'])) {
            return [
                'file' => (string)($value['sha256'] ?? $value['storedName'] ?? $value['url'] ?? ''),
                'name' => (string)($value['name'] ?? ''),
                'size' => (int)($value['size'] ?? 0),
            ];
        }
        $isList = array_keys($value) === range(0, count($value) - 1);
        if ($isList) return array_map('oxyfitFormDedupeCanonical', $value);
        ksort($value);
        $out = [];
        foreach ($value as $k => $v) $out[$k] = oxyfitFormDedupeCanonical($v);
        return $out;
    }
    return $value;
}

function oxyfitFormCleanupUploads(array $clean): void {
    $base = dirname(__DIR__, 2) . '/uploads/forms/';
    $walk = static function ($value) use (&$walk, $base) {
        if (!is_array($value)) return;
        if (!empty($value['storedName']) && is_string($value['storedName'])) {
            $stored = $value['storedName'];
            if (strpos($stored, '..') === false) {
                $full = $base . $stored;
                if (is_file($full)) @unlink($full);
            }
            return;
        }
        foreach ($value as $v) $walk($v);
    };
    $walk($clean);
}

function oxyfitValidateFormSubmission(array $schema, array $input, string $formId, array &$fieldErrors): array {
    $clean = [];
    $fields = $schema['fields'] ?? [];
    $byId = [];
    foreach ($fields as $bf) if (is_array($bf) && isset($bf['id'])) $byId[$bf['id']] = $bf;
    foreach ($fields as $field) {
        $id = $field['id'];
        $type = $field['type'];
        if (in_array($type, oxyfitFormDisplayTypes(), true)) continue;
        if (!oxyfitFormFieldVisibleInSchema($field, $input, $byId)) continue;
        $rawVal = $input[$id] ?? null;
        $required = !empty($field['required']);
        $isEmpty = $rawVal === null || $rawVal === '' || (is_array($rawVal) && count($rawVal) === 0) || $rawVal === false;
        if ($isEmpty) {
            if ($required) {
                $fieldErrors[$id] = $field['label'] . ' is required.';
            }
            $clean[$id] = $type === 'consent' ? false : (in_array($type, ['checkboxes', 'multiselect'], true) ? [] : '');
            continue;
        }
        $val = $rawVal;
        $error = '';
        $validation = $field['validation'] ?? [];
        $isRepeatable = !empty($field['repeatable']);
        if ($isRepeatable) {
            $items = is_array($rawVal) && array_keys($rawVal) === range(0, count($rawVal) - 1) ? $rawVal : [$rawVal];
            $minR = max(1, (int)($field['minRepeats'] ?? 1));
            $maxR = max($minR, (int)($field['maxRepeats'] ?? 10));
            if (count($items) < $minR) $fieldErrors[$id] = $field['label'] . " requires at least {$minR} entries.";
            if (count($items) > $maxR) $fieldErrors[$id] = $field['label'] . " allows at most {$maxR} entries.";
            $cleanItems = [];
            $singleField = $field;
            unset($singleField['repeatable']);
            foreach ($items as $ri => $item) {
                $sub = oxyfitValidateFormSubmission(['fields' => [array_merge($singleField, ['required' => true, 'id' => $id])]], [$id => $item], $formId, $fieldErrors);
                if (isset($fieldErrors[$id])) break;
                $cleanItems[] = $sub[$id] ?? '';
            }
            if (!isset($fieldErrors[$id])) $clean[$id] = $cleanItems;
            continue;
        }
        switch ($type) {
            case 'text':
            case 'address':
                if (!is_scalar($val)) { $error = 'Invalid text value.'; break; }
                $val = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$val) ?? '';
                $val = trim($val);
                $max = (int)($validation['maxLength'] ?? ($type === 'address' ? 500 : 1000));
                if (function_exists('mb_strlen') ? mb_strlen($val) > $max : strlen($val) > $max) $error = "Maximum {$max} characters allowed.";
                if (!$error && !empty($validation['pattern']) && @preg_match('/' . str_replace('/', '\\/', $validation['pattern']) . '/u', $val) !== 1) $error = 'Please match the requested format.';
                break;
            case 'textarea':
                if (!is_scalar($val)) { $error = 'Invalid text value.'; break; }
                $val = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$val) ?? '';
                $val = trim($val);
                $max = (int)($validation['maxLength'] ?? 5000);
                if ((function_exists('mb_strlen') ? mb_strlen($val) : strlen($val)) > $max) $error = "Maximum {$max} characters allowed.";
                break;
            case 'email':
                $ev = validateEmailValue((string)$val, true);
                if (empty($ev['valid'])) $error = $ev['error'] ?: 'Please enter a valid email address.';
                else $val = $ev['email'];
                break;
            case 'phone':
                $digits = preg_replace('/\D/', '', (string)$val);
                if (strlen($digits) < 7 || strlen($digits) > 15) $error = 'Please enter a valid phone number.';
                else $val = '+' . $digits;
                break;
            case 'number':
                if (!is_numeric($val)) { $error = 'Please enter a number.'; break; }
                $val = (float)$val;
                if (isset($validation['min']) && $val < $validation['min']) $error = 'Value is below the minimum.';
                if (!$error && isset($validation['max']) && $val > $validation['max']) $error = 'Value is above the maximum.';
                break;
            case 'date':
                $d = DateTime::createFromFormat('Y-m-d', (string)$val);
                if (!$d || $d->format('Y-m-d') !== (string)$val) $error = 'Please enter a valid date.';
                break;
            case 'time':
                if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string)$val)) $error = 'Please enter a valid time (HH:MM).';
                break;
            case 'datetime':
                $dtv = substr(str_replace(' ', 'T', (string)$val), 0, 16);
                $dt = DateTime::createFromFormat('Y-m-d\TH:i', $dtv);
                if (!$dt || $dt->format('Y-m-d\TH:i') !== $dtv) $error = 'Please enter a valid date and time.';
                else $val = $dtv;
                break;
            case 'scale':
                $smin = (int)($validation['min'] ?? 1);
                $smax = (int)($validation['max'] ?? 5);
                if (!is_numeric($val) || (float)$val != (int)$val || (int)$val < $smin || (int)$val > $smax) $error = "Choose a value from {$smin} to {$smax}.";
                else $val = (int)$val;
                break;
            case 'dropdown':
            case 'radio':
                $allowedVals = array_column($field['options'] ?? [], 'value');
                if (!is_scalar($val) || !in_array((string)$val, $allowedVals, true)) $error = 'Please select a valid option.';
                else $val = (string)$val;
                break;
            case 'multiselect':
            case 'checkboxes':
                if (!is_array($val)) $val = [$val];
                $allowedVals = array_column($field['options'] ?? [], 'value');
                $chosen = [];
                foreach ($val as $v) {
                    if (!is_scalar($v) || !in_array((string)$v, $allowedVals, true)) { $error = 'Please select valid options.'; break; }
                    $chosen[] = (string)$v;
                }
                $val = array_values(array_unique($chosen));
                break;
            case 'url':
                $u = trim((string)$val);
                if (strlen($u) > 2000 || !filter_var($u, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $u)) $error = 'Please enter a valid http(s) URL.';
                else $val = $u;
                break;
            case 'rating':
                $max = (int)($validation['max'] ?? 5);
                if (!is_numeric($val) || (float)$val < 1 || (float)$val > $max) $error = "Rating must be between 1 and {$max}.";
                else $val = (int)$val;
                break;
            case 'yes_no':
                $b = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($b === null && !in_array(strtolower((string)$val), ['yes', 'no', '1', '0'], true)) $error = 'Please choose Yes or No.';
                else $val = $b !== null ? $b : in_array(strtolower((string)$val), ['yes', '1'], true);
                break;
            case 'consent':
                $b = filter_var($val, FILTER_VALIDATE_BOOLEAN);
                if (!$b) $error = 'Consent is required.';
                else $val = true;
                break;
            case 'terms':
                $b = filter_var($val, FILTER_VALIDATE_BOOLEAN);
                if (!$b) $error = 'You must accept the terms to continue.';
                else $val = true;
                break;
            case 'signature':
                if (is_string($val) && strpos($val, 'data:image/') === 0) {
                    $chk = validateUploadedFileData($val, 1048576, ['image/png', 'image/jpeg', 'image/webp']);
                    if (!$chk['valid']) $error = $chk['error'] ?: 'Invalid signature image.';
                    else $val = ['type' => 'image', 'mime' => $chk['mime'] ?? 'image/png', 'size' => (int)($chk['size'] ?? 0), 'data' => $chk['data']];
                } else {
                    $s = oxyfitSafeText($val, 200);
                    if ((function_exists('mb_strlen') ? mb_strlen($s) : strlen($s)) < 2) $error = 'Please type your full name as a signature.';
                    else $val = ['type' => 'typed', 'text' => $s];
                }
                break;
            case 'file':
            case 'image':
                $mimes = $type === 'image'
                    ? ['image/jpeg', 'image/png', 'image/webp', 'image/gif']
                    : ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'text/plain', 'text/csv',
                       'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
                $maxMb = (int)($validation['maxSizeMb'] ?? 5);
                $vals = is_array($val) ? $val : [$val];
                $stored = [];
                foreach ($vals as $single) {
                    if (!is_string($single)) { $error = 'Invalid upload.'; break; }
                    $chk = validateUploadedFileData($single, $maxMb * 1048576, $mimes);
                    if (!$chk['valid']) { $error = $chk['error'] ?? 'Invalid upload.'; break; }
                    $saved = oxyfitFormStoreUpload($formId, $chk, (string)($field['label'] ?? 'upload'));
                    if (empty($saved)) { $error = 'Upload could not be stored.'; break; }
                    $stored[] = $saved;
                }
                if (!$error) $val = count($stored) === 1 ? $stored[0] : $stored;
                break;
            default:
                $val = oxyfitPlatformCleanArray($val, 0, 2, 1000);
        }
        if ($error !== '') {
            $fieldErrors[$id] = $error;
            continue;
        }
        $clean[$id] = $val;
    }
    return $clean;
}

function oxyfitHandleFormsRoutes(PDO $db, string $path, string $method): void {
    // ----- Public form fetch / submit -----
    if ($path === '/public/forms' && $method === 'GET') {
        $slug = trim((string)($_GET['slug'] ?? ($_GET['id'] ?? '')));
        if ($slug === '') jsonError('Form not found.', 404);
        $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE slug = ? OR id = ? LIMIT 1");
        $stmt->execute([$slug, $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'published') jsonError('Form not found or not published.', 404);
        $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
        $latest->execute([$row['id']]);
        $schemaJson = $latest->fetchColumn();
        if ($schemaJson) $row['schemaJson'] = $schemaJson;
        $form = oxyfitFormRowToDto($row, true);
        $form['schemaJson'] = null;
        $form = oxyfitFormRowToDto(array_merge($row, ['schemaJson' => $schemaJson ?: '']), true);

        $user = getCurrentUser();
        $needAuth = $form['requireAuth'] || !$form['allowPublic'];
        if ($needAuth && !$user) jsonError('Please sign in to open this form.', 401);
        if ($user && (string)($user['institutionId'] ?? 'inst_default') !== (string)$form['institutionId'] && !isRootUser($user)) {
            jsonError('403 Forbidden. This form belongs to another organisation.', 403);
        }
        if (!empty($form['allowedRoles'])) {
            if (!$user) jsonError('Please sign in to open this form.', 401);
            $role = oxyfitPlatformUserRole($user);
            $allowed = array_map('normalizeRoleKey', $form['allowedRoles']);
            if (!isRootUser($user) && !in_array($role, $allowed, true)) jsonError('403 Forbidden. Your role cannot access this form.', 403);
        }
        if (!$user && !$form['allowPublic']) jsonError('403 Forbidden. This form is not public.', 403);
        if ($user && !empty($form['branchId']) && !oxyfitPlatformCanAccessBranch($user, (string)$form['institutionId'], (string)$form['branchId'])) {
            jsonError('403 Forbidden. This form is restricted to another branch.', 403);
        }
        $availability = oxyfitFormAvailabilityCheck($db, $row, true);
        if (empty($availability['available'])) {
            jsonError($availability['message'], (int)$availability['httpStatus']);
        }
        jsonResponse(['success' => true, 'form' => oxyfitFormPublicDto($form), 'availability' => $availability]);
    }

    if ($path === '/public/forms/submit' && $method === 'POST') {
        if (!checkRateLimit('public_form_submit:' . getClientIp(), 30, 300)) {
            jsonError('Too many form submissions. Please wait a moment and try again.', 429);
        }
        $body = getJsonBody();
        if (trim((string)($body['website'] ?? '')) !== '') {
            jsonResponse(['success' => true, 'submissionId' => '', 'message' => 'Thank you. Your response has been received.']);
        }
        $slug = trim((string)($body['formId'] ?? ($body['id'] ?? ($body['slug'] ?? ''))));
        if ($slug === '') jsonError('Form not found.', 404);
        $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE slug = ? OR id = ? LIMIT 1");
        $stmt->execute([$slug, $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'published') jsonError('Form not found or not published.', 404);
        $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
        $latest->execute([$row['id']]);
        $schemaJson = $latest->fetchColumn();
        if ($schemaJson) $row['schemaJson'] = $schemaJson;
        $form = oxyfitFormRowToDto($row, true);

        $user = getCurrentUser();
        if (($form['requireAuth'] || !$form['allowPublic']) && !$user) jsonError('Please sign in to submit this form.', 401);
        $formPurpose = (string)($form['settings']['purpose'] ?? 'general');
        if (in_array($formPurpose, ['pt_assessment', 'staff_onboarding'], true) && !$user) jsonError('Please sign in to submit this form.', 401);
        if ($formPurpose === 'staff_onboarding' && normalizeRoleKey($user['role'] ?? '') === 'member') jsonError('403 Forbidden. Staff onboarding forms are for staff accounts.', 403);
        if ($user && (string)($user['institutionId'] ?? 'inst_default') !== (string)$form['institutionId'] && !isRootUser($user)) {
            jsonError('403 Forbidden. This form belongs to another organisation.', 403);
        }
        if (!empty($form['allowedRoles'])) {
            if (!$user) jsonError('Please sign in to submit this form.', 401);
            $role = oxyfitPlatformUserRole($user);
            if (!isRootUser($user) && !in_array($role, array_map('normalizeRoleKey', $form['allowedRoles']), true)) {
                jsonError('403 Forbidden. Your role cannot submit this form.', 403);
            }
        }
        if ($user && !empty($form['branchId']) && !oxyfitPlatformCanAccessBranch($user, (string)$form['institutionId'], (string)$form['branchId'])) {
            jsonError('403 Forbidden. This form is restricted to another branch.', 403);
        }
        $availability = oxyfitFormAvailabilityCheck($db, $row, true);
        if (empty($availability['available'])) {
            jsonError($availability['message'], (int)$availability['httpStatus']);
        }
        if (!empty($form['onePerMember'])) {
            if ($user) {
                $oneStmt = $db->prepare("SELECT id FROM dynamic_form_submissions WHERE formId = ? AND userId = ? LIMIT 1");
                $oneStmt->execute([$form['id'], (string)($user['id'] ?? '')]);
                if ($oneStmt->fetchColumn()) jsonError('You have already submitted this form. Only one response per member is allowed.', 409);
            }
        }
        if (!$user) {
            $protectErrors = [];
            if (!oxyfitValidateFormProtection($body, 'custom_form', $protectErrors)) {
                jsonError($protectErrors['formToken'] ?? 'Form verification failed. Please refresh the page and try again.', 400, ['fieldErrors' => $protectErrors]);
            }
        }
        $input = $body['data'] ?? ($body['answers'] ?? null);
        if (!is_array($input)) jsonError('Please complete the form.', 400);
        $input = oxyfitPlatformCleanArray($input, 0, 4, 100000, 200);
        $fieldErrors = [];
        $clean = oxyfitValidateFormSubmission($form, $input, $form['id'], $fieldErrors);
        if (!empty($fieldErrors)) {
            jsonError('Please fix the highlighted fields.', 400, ['fieldErrors' => $fieldErrors]);
        }
        $instId = $form['institutionId'];
        $branchId = $form['branchId'] ?: ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $responderName = '';
        $responderEmail = '';
        foreach ($form['fields'] as $f) {
            if (($f['type'] ?? '') === 'email' && !empty($clean[$f['id']]) && is_string($clean[$f['id']])) $responderEmail = $clean[$f['id']];
            if (!$responderName && in_array($f['type'] ?? '', ['text', 'signature'], true) && !empty($clean[$f['id']])) {
                $cv = $clean[$f['id']];
                if (is_string($cv)) $responderName = $cv;
                elseif (is_array($cv) && !empty($cv['text'])) $responderName = (string)$cv['text'];
            }
        }
        if ($user) {
            if ($responderName === '') $responderName = (string)($user['name'] ?? $user['username'] ?? '');
            if ($responderEmail === '') $responderEmail = (string)($user['email'] ?? '');
        }
        if (!empty($form['onePerMember']) && !$user && $responderEmail !== '') {
            $oneStmt = $db->prepare("SELECT id FROM dynamic_form_submissions WHERE formId = ? AND LOWER(responderEmail) = LOWER(?) LIMIT 1");
            $oneStmt->execute([$form['id'], $responderEmail]);
            if ($oneStmt->fetchColumn()) {
                oxyfitFormCleanupUploads($clean);
                jsonError('This email has already submitted this form. Only one response per member is allowed.', 409);
            }
        }
        // Re-check the submission cap immediately before inserting to narrow race windows.
        if ((int)($row['maxSubmissions'] ?? 0) > 0) {
            $capStmt = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE formId = ?");
            $capStmt->execute([$form['id']]);
            if ((int)$capStmt->fetchColumn() >= (int)$row['maxSubmissions']) {
                oxyfitFormCleanupUploads($clean);
                try {
                    $db->prepare("UPDATE dynamic_forms SET closedAt = ?, closedReason = 'max_submissions', updatedAt = ? WHERE id = ? AND (closedAt IS NULL OR closedAt = '')")
                        ->execute([date('c'), date('c'), $row['id']]);
                } catch (Throwable $e) {}
                jsonError('This form has reached its maximum number of responses and is now closed.', 410);
            }
        }
        $dataJson = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ip = getClientIp();
        // Duplicate prevention: identical response from same responder/IP within 2 minutes is rejected.
        // Compare canonicalised payloads so regenerated upload filenames do not defeat detection.
        $dedupeCandidate = json_encode(oxyfitFormDedupeCanonical($clean), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $dup = $db->prepare("SELECT dataJson FROM dynamic_form_submissions WHERE formId = ? AND ipAddress = ? AND createdAt >= ? LIMIT 100");
        $dup->execute([$form['id'], $ip, date('c', time() - 120)]);
        foreach ($dup->fetchAll(PDO::FETCH_COLUMN) as $recentJson) {
            $recentData = json_decode((string)$recentJson, true);
            if (!is_array($recentData)) continue;
            $recentCanonical = json_encode(oxyfitFormDedupeCanonical($recentData), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($recentCanonical === $dedupeCandidate) {
                oxyfitFormCleanupUploads($clean);
                jsonError('This response has already been submitted. Please wait before submitting again.', 409);
            }
        }
        $subId = generateUuid('sub');
        $now = date('c');
        try {
            $db->prepare("INSERT INTO dynamic_form_submissions (id, formId, formVersion, institutionId, branchId, userId, responderName, responderEmail, dataJson, status, ipAddress, userAgent, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'submitted', ?, ?, ?)")
                ->execute([
                    $subId, $form['id'], $form['version'], $instId, $branchId,
                    $user['id'] ?? null, $responderName !== '' ? $responderName : null,
                    $responderEmail !== '' ? $responderEmail : null, $dataJson, $ip,
                    substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $now
                ]);
            $db->prepare("INSERT INTO dynamic_form_submission_events (id, submissionId, formId, institutionId, action, actorId, actorName, note, createdAt) VALUES (?, ?, ?, ?, 'submitted', ?, ?, ?, ?)")
                ->execute([generateUuid('subev'), $subId, $form['id'], $instId, $user['id'] ?? null, $responderName ?: 'Guest', 'Response submitted', $now]);
        } catch (Throwable $e) {
            error_log('[FormSubmit] ' . $e->getMessage());
            jsonError('We could not save your response right now. Please try again shortly.', 500);
        }
        logAudit('forms', 'submission_created', 'dynamic_form_submission', $subId, "New response submitted for form '{$form['title']}' ({$form['id']}).", ['formId' => $form['id'], 'version' => $form['version']], $user, $instId, $branchId);
        $crmLead = null;
        if (!empty($form['settings']['createCrmLead'])) {
            $crmLead = oxyfitFormCreateCrmLead($db, $form, $clean, $subId, $instId, $branchId, $responderName, $responderEmail);
        }
        $link = oxyfitFormApplyPurpose($db, $form, $clean, $subId, $instId, $branchId, $user, $responderName, $responderEmail);
        if (!$link && $crmLead && !empty($crmLead['id'])) $link = ['type' => 'enquiry', 'id' => $crmLead['id']];
        try {
            $db->prepare("UPDATE dynamic_form_submissions SET purpose = ?, linkedEntityType = ?, linkedEntityId = ? WHERE id = ?")
                ->execute([$formPurpose, $link['type'] ?? null, $link['id'] ?? null, $subId]);
        } catch (Throwable $e) {
            error_log('[FormSubmitLink] ' . $e->getMessage());
        }
        require_once __DIR__ . '/../../includes/services/form_notifications.php';
        $notifyResult = oxyfitFormQueueResponseNotification($db, $form, $clean, $subId, $instId, $branchId, $responderName, $responderEmail, $user);
        try {
            $notifySettings = $notifyResult['settings'] ?? oxyfitFormNotifySettings($db, $form);
            if (!empty($notifySettings['notifyRespondent']) && $responderEmail !== '' && filter_var($responderEmail, FILTER_VALIDATE_EMAIL)) {
                $msg = trim((string)($form['submitMessage'] ?? '')) ?: 'Thank you. Your response has been received.';
                oxyfitPlatformNotify($db, $instId, $branchId, $responderEmail, $responderName ?: 'Respondent', "Response received: {$form['title']}", '<p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>', 'form_receipt', ['formId' => $form['id'], 'submissionId' => $subId]);
            }
        } catch (Throwable $e) {
            error_log('[FormNotify] ' . $e->getMessage());
        }
        jsonResponse([
            'success' => true,
            'submissionId' => $subId,
            'reference' => strtoupper(substr($subId, -8)),
            'linkedType' => $link['type'] ?? null,
            'applicationId' => ($link['type'] ?? '') === 'pending_admission' ? $link['id'] : null,
            'message' => trim((string)($form['submitMessage'] ?? '')) ?: 'Thank you. Your response has been received.',
        ]);
    }

    // ----- Forms the signed-in member or staff user can fill in -----
    if ($path === '/forms/available' && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $role = oxyfitPlatformUserRole($user);
        $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE institutionId = ? AND status = 'published' ORDER BY title ASC LIMIT 200");
        $stmt->execute([$instId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $form = oxyfitFormRowToDto($row, false);
            if (!empty($form['allowedRoles']) && !in_array($role, array_map('normalizeRoleKey', $form['allowedRoles']), true)) continue;
            if (!empty($form['branchId']) && !oxyfitPlatformCanAccessBranch($user, $instId, (string)$form['branchId'])) continue;
            $purpose = (string)($form['settings']['purpose'] ?? 'general');
            if ($purpose === 'staff_onboarding' && $role === 'member') continue;
            $availability = oxyfitFormAvailabilityCheck($db, $row, true);
            if (empty($availability['available'])) continue;
            $mine = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE formId = ? AND userId = ?");
            $mine->execute([$row['id'], (string)($user['id'] ?? '')]);
            $count = (int)$mine->fetchColumn();
            $out[] = [
                'id' => $form['id'], 'slug' => $form['slug'], 'title' => $form['title'], 'description' => $form['description'],
                'purpose' => $purpose, 'endsAt' => $form['endsAt'], 'mySubmissions' => $count,
                'canSubmit' => !($form['onePerMember'] && $count > 0),
            ];
        }
        jsonResponse(['success' => true, 'forms' => $out]);
    }

    // ----- Authenticated management -----
    if ($path === '/forms') {
        if ($method === 'GET') {
            $user = oxyfitFormRequireAction('view');
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id !== '') {
                $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? OR slug = ? LIMIT 1");
                $stmt->execute([$id, $id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) jsonError('Form not found.', 404);
                if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                    jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
                }
                if (!oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) {
                    jsonError('403 Forbidden. Branch access denied.', 403);
                }
                $latest = $db->prepare("SELECT schemaJson, version, createdAt FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
                $latest->execute([$row['id']]);
                $ver = $latest->fetch(PDO::FETCH_ASSOC);
                if ($ver && !empty($ver['schemaJson'])) $row['schemaJson'] = $ver['schemaJson'];
                $dto = oxyfitFormRowToDto($row, true);
                $cnt = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE formId = ?");
                $cnt->execute([$row['id']]);
                $dto['submissionCount'] = (int)$cnt->fetchColumn();
                $versions = $db->prepare("SELECT id, version, createdBy, createdAt FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 30");
                $versions->execute([$row['id']]);
                $dto['versions'] = $versions->fetchAll(PDO::FETCH_ASSOC);
                jsonResponse(['success' => true, 'form' => $dto]);
            }
            $params = [];
            $where = [];
            if (isRootUser($user)) {
                $reqInst = trim((string)($_GET['institutionId'] ?? ''));
                if ($reqInst !== '' && strtolower($reqInst) !== 'all') { $where[] = 'institutionId = ?'; $params[] = $reqInst; }
            } else {
                $where[] = 'institutionId = ?';
                $params[] = (string)($user['institutionId'] ?? 'inst_default');
                if (!oxyfitPlatformIsTenantWide($user)) {
                    $allowedBranches = getScopedBranchIds($user, $db);
                    if ($allowedBranches !== null) {
                        if (empty($allowedBranches)) { $where[] = '1=0'; }
                        else {
                            $in = implode(',', array_fill(0, count($allowedBranches), '?'));
                            $where[] = "(branchId IS NULL OR branchId = '' OR branchId IN ($in))";
                            foreach ($allowedBranches as $b) $params[] = $b;
                        }
                    }
                }
            }
            if (!isset($_GET['status']) || trim((string)$_GET['status']) === '') {
                $where[] = "status != 'archived'";
            } elseif (strtolower(trim((string)$_GET['status'])) !== 'all') {
                $where[] = 'status = ?';
                $params[] = strtolower(trim((string)$_GET['status']));
            }
            $sql = "SELECT * FROM dynamic_forms" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY updatedAt DESC, createdAt DESC LIMIT 300";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $forms = [];
            foreach ($rows as $row) {
                $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
                $latest->execute([$row['id']]);
                $sj = $latest->fetchColumn();
                if ($sj) $row['schemaJson'] = $sj;
                $dto = oxyfitFormRowToDto($row, true);
                $cnt = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE formId = ?");
                $cnt->execute([$row['id']]);
                $dto['submissionCount'] = (int)$cnt->fetchColumn();
                $forms[] = $dto;
            }
            jsonResponse(['success' => true, 'forms' => $forms]);
        }

        if ($method === 'POST') {
            $user = oxyfitFormRequireAction('create');
            $body = getJsonBody();
            $errors = [];
            $title = oxyfitSafeText($body['title'] ?? '', 200);
            if ($title === '' || (function_exists('mb_strlen') ? mb_strlen($title) : strlen($title)) < 2) $errors[] = 'Form title is required.';
            $schema = oxyfitNormalizeFormSchema($body['fields'] ?? [], $errors);
            $instId = oxyfitPlatformResolveInstitutionId($db, $user, $body['institutionId'] ?? null, true);
            if (!isRootUser($user)) $instId = (string)($user['institutionId'] ?? 'inst_default');
            $instCheck = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
            $instCheck->execute([$instId]);
            if (!$instCheck->fetchColumn()) $errors[] = 'Organisation not found.';
            $branchId = trim((string)($body['branchId'] ?? ''));
            if ($branchId === 'all') $branchId = '';
            if ($branchId !== '' && !oxyfitPlatformCanAccessBranch($user, $instId, $branchId)) $errors[] = 'You cannot create forms for that branch.';
            if ($branchId === '' && !isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $branchId = (string)($user['branchId'] ?? '');
            }
            if ($branchId !== '') {
                $bChk = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
                $bChk->execute([$instId, $branchId, $branchId]);
                if (!$bChk->fetchColumn()) $errors[] = 'Branch not found in this organisation.';
            }
            $notifyEmail = trim((string)($body['notifyEmail'] ?? ''));
            if ($notifyEmail !== '' && !filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Notification email is invalid.';
            $allowedRolesIn = $body['allowedRoles'] ?? [];
            $allowedRoles = [];
            if (is_array($allowedRolesIn)) {
                foreach ($allowedRolesIn as $r) {
                    $r = normalizeRoleKey((string)$r);
                    if (in_array($r, OXYFIT_ROLES, true) && $r !== 'root') $allowedRoles[] = $r;
                }
            }
            $allowPublic = filter_var($body['allowPublic'] ?? false, FILTER_VALIDATE_BOOLEAN) === true;
            $requireAuth = array_key_exists('requireAuth', $body) ? filter_var($body['requireAuth'], FILTER_VALIDATE_BOOLEAN) === true : !$allowPublic;
            $accessMode = $allowPublic ? 'public' : ($allowedRoles ? 'restricted' : 'internal');
            if ($allowPublic && !empty($allowedRoles)) $accessMode = 'public_restricted';
            if ($allowPublic && $requireAuth && empty($allowedRoles)) $accessMode = 'authenticated';
            if (!empty($errors)) {
                jsonError(implode(' ', $errors), 400, ['fieldErrors' => ['fields' => implode(' ', $errors)]]);
            }
            $slug = oxyfitFormUniqueSlug($db, (string)($body['slug'] ?? $title));
            $status = strtolower(trim((string)($body['status'] ?? 'draft')));
            if (!in_array($status, ['draft', 'published'], true)) $status = 'draft';
            $settings = oxyfitFormCleanSettings($body['settings'] ?? []);
            $schedule = oxyfitFormNormalizeScheduleFields($body, null, $errors);
            if (!empty($errors)) jsonError(implode(' ', array_unique($errors)), 400, ['fieldErrors' => ['fields' => implode(' ', array_unique($errors))]]);
            $id = generateUuid('frm');
            $now = date('c');
            $schemaJson = json_encode($schema['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $db->prepare("INSERT INTO dynamic_forms (id, institutionId, branchId, title, description, slug, status, version, accessMode, allowedRolesJson, requireAuth, allowPublic, submitMessage, notifyEmail, settingsJson, createdBy, createdAt, updatedAt, publishedAt, startsAt, endsAt, timezone, maxSubmissions, onePerMember, themeJson) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $id, $instId, $branchId !== '' ? $branchId : null, $title,
                    oxyfitSafeText($body['description'] ?? '', 2000), $slug, $status, $accessMode,
                    json_encode(array_values(array_unique($allowedRoles))), $requireAuth ? 1 : 0, $allowPublic ? 1 : 0,
                    oxyfitSafeText($body['submitMessage'] ?? '', 1000), $notifyEmail !== '' ? strtolower($notifyEmail) : null,
                    json_encode($settings), $user['id'] ?? '', $now, $now, $status === 'published' ? $now : null,
                    $schedule['startsAt'], $schedule['endsAt'], $schedule['timezone'], $schedule['maxSubmissions'], $schedule['onePerMember'], $schedule['themeJson']
                ]);
            $db->prepare("INSERT INTO dynamic_form_versions (id, formId, version, schemaJson, createdBy, createdAt) VALUES (?, ?, 1, ?, ?, ?)")
                ->execute([generateUuid('frmv'), $id, json_encode(['fields' => $schema['fields'], 'pageCount' => $schema['pageCount']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $user['id'] ?? '', $now]);
            logAudit('forms', 'form_created', 'dynamic_form', $id, "Created form '{$title}' ({$slug}).", ['status' => $status, 'fields' => count($schema['fields'])], $user, $instId, $branchId ?: null);
            $row = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ?");
            $row->execute([$id]);
            $saved = $row->fetch(PDO::FETCH_ASSOC);
            $saved['schemaJson'] = json_encode(['fields' => $schema['fields'], 'pageCount' => $schema['pageCount']]);
            jsonResponse(['success' => true, 'form' => oxyfitFormRowToDto($saved, true), 'message' => 'Form created.']);
        }

        if ($method === 'PUT') {
            $user = oxyfitFormRequireAction('edit');
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('Form ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Form not found.', 404);
            if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
            }
            if (!oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) {
                jsonError('403 Forbidden. Branch access denied.', 403);
            }
            if (($row['status'] ?? '') === 'archived') jsonError('Archived forms cannot be edited.', 400);
            $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
            $latest->execute([$row['id']]);
            $prevSchema = json_decode((string)$latest->fetchColumn(), true);
            $prevFields = is_array($prevSchema) ? ($prevSchema['fields'] ?? []) : [];
            $errors = [];
            $title = array_key_exists('title', $body) ? oxyfitSafeText($body['title'], 200) : $row['title'];
            if ($title === '') $errors[] = 'Form title is required.';
            $fieldsIn = array_key_exists('fields', $body) ? $body['fields'] : $prevFields;
            $schema = oxyfitNormalizeFormSchema($fieldsIn, $errors);
            $notifyEmail = array_key_exists('notifyEmail', $body) ? trim((string)$body['notifyEmail']) : (string)($row['notifyEmail'] ?? '');
            if ($notifyEmail !== '' && !filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Notification email is invalid.';
            $allowPublic = array_key_exists('allowPublic', $body) ? filter_var($body['allowPublic'], FILTER_VALIDATE_BOOLEAN) === true : ((int)($row['allowPublic'] ?? 0) === 1);
            $requireAuth = array_key_exists('requireAuth', $body) ? filter_var($body['requireAuth'], FILTER_VALIDATE_BOOLEAN) === true : ((int)($row['requireAuth'] ?? 1) === 1);
            $allowedRoles = $row['allowedRolesJson'] ? (json_decode((string)$row['allowedRolesJson'], true) ?: []) : [];
            if (array_key_exists('allowedRoles', $body) && is_array($body['allowedRoles'])) {
                $allowedRoles = [];
                foreach ($body['allowedRoles'] as $r) {
                    $r = normalizeRoleKey((string)$r);
                    if (in_array($r, OXYFIT_ROLES, true) && $r !== 'root') $allowedRoles[] = $r;
                }
            }
            $accessMode = $allowPublic ? (!empty($allowedRoles) ? 'public_restricted' : ($requireAuth ? 'authenticated' : 'public')) : ($allowedRoles ? 'restricted' : 'internal');
            $branchId = array_key_exists('branchId', $body) ? trim((string)$body['branchId']) : (string)($row['branchId'] ?? '');
            if ($branchId === 'all') $branchId = '';
            if ($branchId !== '' && !oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $branchId)) $errors[] = 'You cannot assign that branch.';
            if (!empty($errors)) jsonError(implode(' ', $errors), 400, ['fieldErrors' => ['fields' => implode(' ', $errors)]]);
            $settings = array_key_exists('settings', $body) && is_array($body['settings'])
                ? oxyfitFormCleanSettings($body['settings'])
                : (json_decode((string)($row['settingsJson'] ?? ''), true) ?: []);
            $scheduleErrors = [];
            $schedule = oxyfitFormNormalizeScheduleFields($body, $row, $scheduleErrors);
            if (!empty($scheduleErrors)) jsonError(implode(' ', array_unique($scheduleErrors)), 400, ['fieldErrors' => ['fields' => implode(' ', array_unique($scheduleErrors))]]);
            $status = strtolower(trim((string)($body['status'] ?? $row['status'])));
            if (!in_array($status, ['draft', 'published'], true)) $status = $row['status'];
            $status = $status === 'published' ? 'published' : 'draft';
            $newVersion = (int)($row['version'] ?? 1) + 1;
            $now = date('c');
            $schemaPack = json_encode(['fields' => $schema['fields'], 'pageCount' => $schema['pageCount']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $resetClosed = filter_var($body['reopen'] ?? false, FILTER_VALIDATE_BOOLEAN) === true
                || array_key_exists('startsAt', $body) || array_key_exists('endsAt', $body)
                || array_key_exists('maxSubmissions', $body) || array_key_exists('timezone', $body) || array_key_exists('onePerMember', $body);
            $slug = (string)$row['slug'];
            $requestedSlug = trim((string)($body['slug'] ?? ''));
            if ($requestedSlug !== '' && oxyfitFormSlug($requestedSlug, 'form') !== $slug) {
                $slug = oxyfitFormUniqueSlug($db, $requestedSlug, (string)$row['id']);
            }
            $db->prepare("UPDATE dynamic_forms SET slug = ?, branchId = ?, title = ?, description = ?, status = ?, version = ?, accessMode = ?, allowedRolesJson = ?, requireAuth = ?, allowPublic = ?, submitMessage = ?, notifyEmail = ?, settingsJson = ?, updatedAt = ?, publishedAt = ?, startsAt = ?, endsAt = ?, timezone = ?, maxSubmissions = ?, onePerMember = ?, themeJson = ?, closedAt = ?, closedReason = ? WHERE id = ?")
                ->execute([
                    $slug, $branchId !== '' ? $branchId : null, $title,
                    array_key_exists('description', $body) ? oxyfitSafeText($body['description'], 2000) : $row['description'],
                    $status, $newVersion, $accessMode, json_encode(array_values(array_unique($allowedRoles))),
                    $requireAuth ? 1 : 0, $allowPublic ? 1 : 0,
                    array_key_exists('submitMessage', $body) ? oxyfitSafeText($body['submitMessage'], 1000) : $row['submitMessage'],
                    $notifyEmail !== '' ? strtolower($notifyEmail) : null, json_encode($settings), $now,
                    $status === 'published' ? ($row['publishedAt'] ?: $now) : $row['publishedAt'],
                    $schedule['startsAt'], $schedule['endsAt'], $schedule['timezone'], $schedule['maxSubmissions'], $schedule['onePerMember'], $schedule['themeJson'],
                    $resetClosed ? null : ($row['closedAt'] ?? null), $resetClosed ? null : ($row['closedReason'] ?? null), $row['id']
                ]);
            $db->prepare("INSERT INTO dynamic_form_versions (id, formId, version, schemaJson, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('frmv'), $row['id'], $newVersion, $schemaPack, $user['id'] ?? '', $now]);
            logAudit('forms', 'form_updated', 'dynamic_form', $row['id'], "Updated form '{$title}' to v{$newVersion}.", ['status' => $status, 'fields' => count($schema['fields'])], $user, $row['institutionId'], $row['branchId']);
            $row['slug'] = $slug;
            $row['title'] = $title; $row['description'] = array_key_exists('description', $body) ? oxyfitSafeText($body['description'], 2000) : $row['description'];
            $row['status'] = $status; $row['version'] = $newVersion; $row['schemaJson'] = $schemaPack; $row['branchId'] = $branchId !== '' ? $branchId : null;
            $row['accessMode'] = $accessMode; $row['allowedRolesJson'] = json_encode(array_values(array_unique($allowedRoles)));
            $row['requireAuth'] = $requireAuth ? 1 : 0; $row['allowPublic'] = $allowPublic ? 1 : 0;
            $row['submitMessage'] = array_key_exists('submitMessage', $body) ? oxyfitSafeText($body['submitMessage'], 1000) : $row['submitMessage'];
            $row['notifyEmail'] = $notifyEmail; $row['settingsJson'] = json_encode($settings);
            $row['startsAt'] = $schedule['startsAt']; $row['endsAt'] = $schedule['endsAt']; $row['timezone'] = $schedule['timezone'];
            $row['maxSubmissions'] = $schedule['maxSubmissions']; $row['onePerMember'] = $schedule['onePerMember']; $row['themeJson'] = $schedule['themeJson'];
            if ($resetClosed) { $row['closedAt'] = null; $row['closedReason'] = null; }
            jsonResponse(['success' => true, 'form' => oxyfitFormRowToDto($row, true), 'message' => 'Form saved.']);
        }

        if ($method === 'DELETE') {
            $user = oxyfitFormRequireAction('delete');
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('Form ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Form not found.', 404);
            if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
            }
            if (!oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) {
                jsonError('403 Forbidden. Branch access denied.', 403);
            }
            // Submissions are preserved; archive hides the form from active lists and public URLs.
            $db->prepare("UPDATE dynamic_forms SET status = 'archived', updatedAt = ? WHERE id = ?")->execute([date('c'), $row['id']]);
            logAudit('forms', 'form_archived', 'dynamic_form', $row['id'], "Archived form '{$row['title']}' (submissions preserved).", [], $user, $row['institutionId'], $row['branchId']);
            jsonResponse(['success' => true, 'message' => 'Form archived. Existing submissions were preserved.']);
        }
    }

    if ($path === '/forms/publish' && $method === 'POST') {
        $user = oxyfitFormRequireAction('publish');
        $body = getJsonBody();
        $id = trim((string)($body['id'] ?? ''));
        $action = strtolower(trim((string)($body['action'] ?? ($body['status'] ?? 'publish'))));
        if ($id === '') jsonError('Form ID is required.', 400);
        $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
        $latest->execute([$row['id']]);
        $schema = json_decode((string)$latest->fetchColumn(), true);
        if (!is_array($schema) || empty($schema['fields'])) jsonError('Form has no fields to publish.', 400);
        $publish = in_array($action, ['publish', 'published', '1', 'true'], true);
        if ($publish && empty($row['allowPublic']) && ($row['accessMode'] ?? '') === 'public') {
            // accessMode public always allows public; requirement unique public URL when enabled.
        }
        $now = date('c');
        $newVersion = $publish ? (int)$row['version'] + 1 : (int)$row['version'];
        if ($publish) {
            $db->prepare("UPDATE dynamic_forms SET status = 'published', version = ?, publishedAt = ?, updatedAt = ?, closedAt = NULL, closedReason = NULL WHERE id = ?")
                ->execute([$newVersion, $row['publishedAt'] ?: $now, $now, $row['id']]);
            $db->prepare("INSERT INTO dynamic_form_versions (id, formId, version, schemaJson, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('frmv'), $row['id'], $newVersion, json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $user['id'] ?? '', $now]);
        } else {
            $db->prepare("UPDATE dynamic_forms SET status = 'draft', updatedAt = ? WHERE id = ?")->execute([$now, $row['id']]);
        }
        logAudit('forms', $publish ? 'form_published' : 'form_unpublished', 'dynamic_form', $row['id'], ($publish ? 'Published' : 'Unpublished') . " form '{$row['title']}'.", ['version' => $newVersion], $user, $row['institutionId'], $row['branchId']);
        jsonResponse(['success' => true, 'status' => $publish ? 'published' : 'draft', 'version' => $newVersion, 'slug' => $row['slug'], 'message' => $publish ? 'Form published.' : 'Form moved to draft.']);
    }

    if ($path === '/forms/versions' && $method === 'GET') {
        $user = oxyfitFormRequireAction('view');
        $formId = trim((string)($_GET['formId'] ?? ($_GET['id'] ?? '')));
        if ($formId === '') jsonError('Form ID is required.', 400);
        $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $fStmt->execute([$formId]);
        $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $stmt = $db->prepare("SELECT id, version, schemaJson, createdBy, createdAt FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 100");
        $stmt->execute([$formRow['id']]);
        $versions = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $decoded = json_decode((string)$v['schemaJson'], true) ?: [];
            $versions[] = [
                'id' => $v['id'], 'version' => (int)$v['version'], 'createdBy' => $v['createdBy'],
                'createdAt' => $v['createdAt'], 'fieldCount' => count($decoded['fields'] ?? []),
                'pageCount' => (int)($decoded['pageCount'] ?? 1),
                'schema' => ['fields' => $decoded['fields'] ?? [], 'pageCount' => (int)($decoded['pageCount'] ?? 1)],
            ];
        }
        jsonResponse(['success' => true, 'formId' => $formRow['id'], 'currentVersion' => (int)$formRow['version'], 'versions' => $versions]);
    }

    if ($path === '/forms/close' && $method === 'POST') {
        $user = oxyfitFormRequireAction('edit');
        $body = getJsonBody();
        $id = trim((string)($body['id'] ?? ''));
        $action = strtolower(trim((string)($body['action'] ?? 'close')));
        if ($id === '') jsonError('Form ID is required.', 400);
        $stmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $now = date('c');
        if ($action === 'reopen') {
            $db->prepare("UPDATE dynamic_forms SET closedAt = NULL, closedReason = NULL, status = CASE WHEN status = 'draft' THEN 'draft' ELSE status END, updatedAt = ? WHERE id = ?")->execute([$now, $row['id']]);
            logAudit('forms', 'form_reopened', 'dynamic_form', $row['id'], "Reopened form '{$row['title']}'.", [], $user, $row['institutionId'], $row['branchId']);
            jsonResponse(['success' => true, 'closedAt' => null, 'closedReason' => null, 'message' => 'Form reopened.']);
        }
        $reason = strtolower(trim((string)($body['reason'] ?? 'manual')));
        if (!in_array($reason, ['manual', 'capacity', 'schedule', 'seasonal', 'other'], true)) $reason = 'manual';
        $db->prepare("UPDATE dynamic_forms SET closedAt = ?, closedReason = ?, updatedAt = ? WHERE id = ?")->execute([$now, $reason, $now, $row['id']]);
        logAudit('forms', 'form_closed', 'dynamic_form', $row['id'], "Closed form '{$row['title']}' ({$reason}).", ['reason' => $reason], $user, $row['institutionId'], $row['branchId']);
        jsonResponse(['success' => true, 'closedAt' => $now, 'closedReason' => $reason, 'message' => 'Form closed. It no longer accepts responses until reopened.']);
    }

    if ($path === '/forms/analytics' && $method === 'GET') {
        $user = oxyfitFormRequireAction('view');
        $formId = trim((string)($_GET['formId'] ?? ($_GET['id'] ?? '')));
        if ($formId === '') jsonError('Form ID is required.', 400);
        $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $fStmt->execute([$formId]);
        $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $allStmt = $db->prepare("SELECT status, createdAt, dataJson FROM dynamic_form_submissions WHERE formId = ? ORDER BY createdAt DESC LIMIT 5000");
        $allStmt->execute([$formRow['id']]);
        $all = $allStmt->fetchAll(PDO::FETCH_ASSOC);
        $statusCounts = ['submitted' => 0, 'reviewed' => 0, 'flagged' => 0, 'archived' => 0];
        $daily = [];
        $today = gmdate('Y-m-d');
        $since7 = gmdate('Y-m-d', time() - 6 * 86400);
        $last7 = 0;
        foreach ($all as $sub) {
            $st = strtolower((string)($sub['status'] ?? 'submitted'));
            $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;
            $day = substr((string)($sub['createdAt'] ?? ''), 0, 10);
            if ($day !== '') $daily[$day] = ($daily[$day] ?? 0) + 1;
            if ($day >= $since7) $last7++;
        }
        ksort($daily);
        $recentDays = [];
        $maxDay = max(1, max(array_values($daily) ?: [1]));
        foreach ($daily as $day => $count) $recentDays[] = ['date' => $day, 'count' => $count, 'pct' => (int)round(($count / $maxDay) * 100)];
        $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
        $latest->execute([$formRow['id']]);
        $schema = json_decode((string)$latest->fetchColumn(), true) ?: [];
        $fields = array_values(array_filter($schema['fields'] ?? [], static fn($f) => is_array($f) && !in_array($f['type'] ?? '', oxyfitFormDisplayTypes(), true)));
        $fieldStats = [];
        $total = count($all);
        foreach ($fields as $f) {
            $filled = 0;
            foreach ($all as $sub) {
                $d = json_decode((string)$sub['dataJson'], true) ?: [];
                $v = $d[$f['id']] ?? null;
                if (!($v === null || $v === '' || $v === [] || $v === false)) $filled++;
            }
            $fieldStats[] = ['id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'filled' => $filled, 'completionRate' => $total > 0 ? (int)round(($filled / $total) * 100) : 0];
        }
        jsonResponse(['success' => true, 'analytics' => [
            'total' => $total, 'today' => $daily[$today] ?? 0, 'last7Days' => $last7,
            'statusCounts' => $statusCounts, 'daily' => array_slice($recentDays, -60),
            'fieldStats' => $fieldStats,
            'conversion' => ($formRow['status'] === 'published') ? ($total > 0 ? 100 : 0) : null,
        ]]);
    }

    if ($path === '/forms/submissions') {
        if ($method === 'GET') {
            $user = oxyfitFormRequireAction('view');
            $formId = trim((string)($_GET['formId'] ?? ''));
            if ($formId === '') jsonError('Form ID is required.', 400);
            $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
            $fStmt->execute([$formId]);
            $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$formRow) jsonError('Form not found.', 404);
            if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
            }
            if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
                jsonError('403 Forbidden. Branch access denied.', 403);
            }
            $params = [$formRow['id']];
            $where = 'formId = ?';
            if (!empty($_GET['status']) && trim((string)$_GET['status']) !== 'all') {
                $where .= ' AND status = ?';
                $params[] = strtolower(trim((string)$_GET['status']));
            }
            if (!empty($_GET['from'])) {
                $from = trim((string)$_GET['from']);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where .= ' AND createdAt >= ?'; $params[] = $from . 'T00:00:00'; }
            }
            if (!empty($_GET['to'])) {
                $to = trim((string)$_GET['to']);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where .= ' AND createdAt <= ?'; $params[] = $to . 'T23:59:59'; }
            }
            if (!empty($_GET['q'])) {
                $q = trim((string)$_GET['q']);
                if ($q !== '') {
                    $where .= ' AND (responderName LIKE ? OR responderEmail LIKE ? OR dataJson LIKE ? OR id LIKE ?)';
                    $like = '%' . $q . '%';
                    array_push($params, $like, $like, $like, $like);
                }
            }
            $limit = max(1, min(2000, (int)($_GET['limit'] ?? 500)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $countStmt = $db->prepare("SELECT COUNT(*) FROM dynamic_form_submissions WHERE {$where}");
            $countStmt->execute($params);
            $totalRows = (int)$countStmt->fetchColumn();
            $stmt = $db->prepare("SELECT * FROM dynamic_form_submissions WHERE {$where} ORDER BY createdAt DESC LIMIT {$limit} OFFSET {$offset}");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['data'] = json_decode((string)$r['dataJson'], true) ?: [];
                unset($r['dataJson']);
            }
            unset($r);
            $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
            $latest->execute([$formRow['id']]);
            $schema = json_decode((string)$latest->fetchColumn(), true) ?: [];
            jsonResponse([
                'success' => true,
                'form' => ['id' => $formRow['id'], 'title' => $formRow['title'], 'fields' => $schema['fields'] ?? []],
                'submissions' => $rows,
                'total' => $totalRows,
                'limit' => $limit,
                'offset' => $offset,
            ]);
        }
        if ($method === 'PUT') {
            $user = oxyfitFormRequireAction('edit');
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('Submission ID is required.', 400);
            $stmt = $db->prepare("SELECT s.*, f.branchId AS formBranchId, f.title AS formTitle FROM dynamic_form_submissions s JOIN dynamic_forms f ON f.id = s.formId WHERE s.id = ? LIMIT 1");
            $stmt->execute([$id]);
            $sub = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sub) jsonError('Submission not found.', 404);
            if (!isRootUser($user) && (string)$sub['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant submission access denied.', 403);
            }
            if (!oxyfitPlatformCanAccessBranch($user, $sub['institutionId'], $sub['branchId'] ?: ($sub['formBranchId'] ?? null))) {
                jsonError('403 Forbidden. Branch access denied.', 403);
            }
            $status = strtolower(trim((string)($body['status'] ?? '')));
            if (!in_array($status, ['submitted', 'reviewed', 'flagged', 'archived'], true)) jsonError('Invalid submission status.', 400);
            $note = oxyfitSafeText($body['note'] ?? '', 1000);
            $now = date('c');
            $db->prepare("UPDATE dynamic_form_submissions SET status = ? WHERE id = ?")->execute([$status, $sub['id']]);
            $db->prepare("INSERT INTO dynamic_form_submission_events (id, submissionId, formId, institutionId, action, actorId, actorName, note, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('subev'), $sub['id'], $sub['formId'], $sub['institutionId'], $status, $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? ''), $note, $now]);
            logAudit('forms', 'submission_updated', 'dynamic_form_submission', $sub['id'], "Submission marked {$status} for form {$sub['formTitle']}.", ['status' => $status], $user, $sub['institutionId'], $sub['branchId'] ?: null);
            jsonResponse(['success' => true, 'status' => $status, 'message' => 'Submission updated.']);
        }
    }

    if ($path === '/forms/notification-settings' && in_array($method, ['GET', 'PUT'], true)) {
        require_once __DIR__ . '/../../includes/services/form_notifications.php';
        $user = oxyfitFormRequireAction($method === 'GET' ? 'view' : 'edit');
        $body = $method === 'PUT' ? getJsonBody() : [];
        $formId = trim((string)($_GET['formId'] ?? ($body['formId'] ?? '')));
        if ($formId === '') jsonError('Form ID is required.', 400);
        $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $fStmt->execute([$formId]);
        $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $formDto = oxyfitFormRowToDto($formRow, false);
        if ($method === 'GET') jsonResponse(['success' => true, 'settings' => oxyfitFormNotifySettings($db, $formDto)]);
        try {
            jsonResponse(['success' => true, 'settings' => oxyfitFormNotifySaveSettings($db, $formDto, $body, $user)]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 422);
        }
    }

    // Signed, expiring attachment links from response emails. The link alone never grants access:
    // the file is served by /forms/download, which re-checks the session, permission, tenant and branch.
    if ($path === '/forms/attachment' && $method === 'GET') {
        require_once __DIR__ . '/../../includes/services/form_notifications.php';
        $tok = oxyfitFormAttachmentVerify((string)($_GET['t'] ?? ''));
        if (!$tok) jsonError('This attachment link is invalid or has expired. Open the submission in OxyFit instead.', 410);
        if (!getCurrentUser()) {
            $fStmt = $db->prepare("SELECT formId FROM dynamic_form_submissions WHERE id = ? LIMIT 1");
            $fStmt->execute([$tok['s']]);
            $fid = (string)($fStmt->fetchColumn() ?: '');
            $appBase = rtrim(oxyfitAppBaseUrlForLinks($db), '/');
            header('Location: ' . ($appBase !== '' ? $appBase . '/' : '../../') . ($fid !== '' ? '#forms/submission/' . rawurlencode($fid) . '/' . rawurlencode($tok['s']) : ''), true, 302);
            exit;
        }
        header('Location: download?' . http_build_query(['submissionId' => $tok['s'], 'fieldId' => $tok['f'], 'index' => $tok['i']]), true, 302);
        exit;
    }

    if ($path === '/forms/download' && $method === 'GET') {
        $user = oxyfitFormRequireAction('view');
        $subId = trim((string)($_GET['submissionId'] ?? ''));
        $fieldId = trim((string)($_GET['fieldId'] ?? ''));
        $idx = max(0, (int)($_GET['index'] ?? 0));
        if ($subId === '' || $fieldId === '') jsonError('Submission and field are required.', 400);
        $stmt = $db->prepare("SELECT * FROM dynamic_form_submissions WHERE id = ? LIMIT 1");
        $stmt->execute([$subId]);
        $sub = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sub) jsonError('Submission not found.', 404);
        $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $fStmt->execute([$sub['formId']]);
        $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $data = json_decode((string)$sub['dataJson'], true) ?: [];
        $val = $data[$fieldId] ?? null;
        $entry = null;
        if (is_array($val)) {
            if (isset($val['storedName'])) $entry = $val;
            elseif (isset($val[$idx]) && is_array($val[$idx])) $entry = $val[$idx];
        }
        if (!$entry || empty($entry['storedName'])) jsonError('File not found for this response.', 404);
        $stored = (string)$entry['storedName'];
        $safeForm = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$formRow['id']) ?: 'form';
        if (strpos($stored, $safeForm . '/') !== 0 || strpos($stored, '..') !== false) jsonError('Invalid file path.', 400);
        $baseName = basename($stored);
        $full = dirname(__DIR__, 2) . '/uploads/forms/' . $safeForm . '/' . $baseName;
        if (!is_file($full)) jsonError('File no longer exists on the server.', 404);
        $downloadName = preg_replace('/[^A-Za-z0-9._\- ]/', '_', (string)($entry['name'] ?? $baseName)) ?: $baseName;
        $mime = (string)($entry['mime'] ?? 'application/octet-stream');
        if (!preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime)) $mime = 'application/octet-stream';
        logAudit('forms', 'submission_file_downloaded', 'dynamic_form_submission', $sub['id'], "Downloaded uploaded file for field {$fieldId}.", ['fieldId' => $fieldId], $user, $formRow['institutionId'], $formRow['branchId']);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . addcslashes($downloadName, '"\\') . '"');
        header('Content-Length: ' . filesize($full));
        header('X-Content-Type-Options: nosniff');
        readfile($full);
        exit;
    }

    if ($path === '/forms/export' && $method === 'GET') {
        $user = oxyfitFormRequireAction('export');
        $formId = trim((string)($_GET['formId'] ?? ($_GET['id'] ?? '')));
        if ($formId === '') jsonError('Form ID is required.', 400);
        $fStmt = $db->prepare("SELECT * FROM dynamic_forms WHERE id = ? LIMIT 1");
        $fStmt->execute([$formId]);
        $formRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) jsonError('Form not found.', 404);
        if (!isRootUser($user) && (string)$formRow['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant form access denied.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, $formRow['institutionId'], $formRow['branchId'])) {
            jsonError('403 Forbidden. Branch access denied.', 403);
        }
        $latest = $db->prepare("SELECT schemaJson FROM dynamic_form_versions WHERE formId = ? ORDER BY version DESC LIMIT 1");
        $latest->execute([$formRow['id']]);
        $schema = json_decode((string)$latest->fetchColumn(), true) ?: [];
        $fields = $schema['fields'] ?? [];
        $inputFields = array_values(array_filter($fields, static fn($f) => is_array($f) && !in_array($f['type'] ?? '', oxyfitFormDisplayTypes(), true)));
        $stmt = $db->prepare("SELECT * FROM dynamic_form_submissions WHERE formId = ? ORDER BY createdAt DESC LIMIT 5000");
        $stmt->execute([$formRow['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        logAudit('forms', 'submissions_exported', 'dynamic_form', $formRow['id'], "Exported " . count($rows) . " submissions for form '{$formRow['title']}'.", ['count' => count($rows)], $user, $formRow['institutionId'], $formRow['branchId']);
        $filename = 'form-' . preg_replace('/[^a-z0-9\-]/', '-', strtolower($formRow['slug'])) . '-' . date('Ymd-His') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $headers = ['Submission ID', 'Submitted At', 'Status', 'Responder', 'Email', 'Version'];
        foreach ($inputFields as $f) $headers[] = $f['label']; 
        fputcsv($out, array_map('sanitizeCsvCell', $headers));
        foreach ($rows as $r) {
            $data = json_decode((string)$r['dataJson'], true) ?: [];
            $line = [$r['id'], $r['createdAt'], $r['status'], $r['responderName'] ?? '', $r['responderEmail'] ?? '', $r['formVersion'] ?? 1];
            foreach ($inputFields as $f) {
                $v = $data[$f['id']] ?? '';
                if (is_array($v)) $v = isset($v['name']) ? ($v['name'] . (isset($v['storedName']) ? ' (' . $v['storedName'] . ')' : '')) : json_encode($v, JSON_UNESCAPED_UNICODE);
                $line[] = sanitizeCsvCell((string)$v);
            }
            fputcsv($out, $line);
        }
        fclose($out);
        exit;
    }
}

// ---------------------------------------------------------------------------
// Personal Training
// ---------------------------------------------------------------------------
function oxyfitPtValidDate(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function oxyfitPtCanManage(array $user): bool {
    // Only tenant managers (and internal platform administration) may create,
    // reassign or amend trainer assignments. Trainers never self-assign.
    $role = oxyfitPlatformUserRole($user);
    return in_array($role, ['root', 'admin', 'global_manager', 'branch_manager'], true);
}

function oxyfitPtCanView(array $user): bool {
    $role = oxyfitPlatformUserRole($user);
    if (in_array($role, ['root', 'admin', 'global_manager', 'branch_manager', 'staff', 'member'], true)) return true;
    return false;
}

function oxyfitPtTenantAllowsMultipleTrainers(PDO $db, string $instId): bool {
    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'ptTenantSettings' LIMIT 1");
        $stmt->execute();
        $decoded = json_decode((string)$stmt->fetchColumn(), true);
        if (is_array($decoded) && isset($decoded[$instId]) && is_array($decoded[$instId])) {
            return filter_var($decoded[$instId]['allowMultipleTrainers'] ?? false, FILTER_VALIDATE_BOOLEAN) === true;
        }
    } catch (Throwable $e) {}
    return false;
}

function oxyfitPtLoadTrainerProfile(PDO $db, string $instId, string $trainerId): array {
    try {
        $stmt = $db->prepare("SELECT * FROM pt_trainer_profiles WHERE institutionId = ? AND trainerId = ? LIMIT 1");
        $stmt->execute([$instId, $trainerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } catch (Throwable $e) {}
    return ['trainerId' => $trainerId, 'designation' => '', 'qualifications' => '', 'specialties' => '', 'bio' => '', 'experienceYears' => null];
}

function oxyfitPtTrainerDto(array $row, ?array $profile = null, bool $includePrivate = false): array {
    $status = strtolower(trim((string)($row['status'] ?? 'active')));
    $out = [
        'id' => (string)$row['id'],
        'name' => (string)($row['name'] ?? ($row['username'] ?? '')),
        'designation' => (string)($profile['designation'] ?? ($row['designation'] ?? '')),
        'qualifications' => (string)($profile['qualifications'] ?? ''),
        'specialties' => (string)($profile['specialties'] ?? ''),
        'bio' => (string)($profile['bio'] ?? ''),
        'experienceYears' => isset($profile['experienceYears']) && $profile['experienceYears'] !== null ? (float)$profile['experienceYears'] : (isset($profile['experienceYears']) ? null : null),
        'role' => oxyfitPlatformUserRole($row),
        'branchId' => $row['branchId'] ?? null,
        'status' => $status !== '' ? $status : 'active',
    ];
    if ($includePrivate) {
        $out['email'] = $row['email'] ?? '';
        $out['username'] = $row['username'] ?? '';
        $out['staffId'] = $row['staffId'] ?? '';
    }
    return $out;
}

function oxyfitPtMemberLimitedDto(array $row): array {
    return [
        'id' => (string)$row['id'],
        'studentId' => (string)($row['studentId'] ?? $row['id']),
        'name' => (string)($row['name'] ?? ''),
        'branchId' => $row['branchId'] ?? null,
        'accountStatus' => $row['accountStatus'] ?? 'active',
    ];
}

function oxyfitPtMemberIdentifiers(PDO $db, array $user): array {
    $student = oxyfitResolveLinkedStudent($db, $user);
    $ids = [];
    $linked = trim((string)($user['linkedStudentId'] ?? ''));
    if ($linked !== '') $ids[] = $linked;
    if ($student) {
        if (!empty($student['id'])) $ids[] = (string)$student['id'];
        if (!empty($student['studentId'])) $ids[] = (string)$student['studentId'];
    }
    return array_values(array_unique(array_filter($ids, static fn($v) => $v !== '')));
}

function oxyfitPtLoadMember(PDO $db, string $instId, string $memberId): ?array {
    $stmt = $db->prepare("SELECT id, institutionId, studentId, name, email, phone, branchId, dob FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
    $stmt->execute([$instId, $memberId, $memberId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function oxyfitPtLoadTrainer(PDO $db, string $instId, string $trainerId): ?array {
    $stmt = $db->prepare("SELECT id, institutionId, staffId, username, name, email, role, branchId, status FROM users WHERE institutionId = ? AND (id = ? OR username = ? OR staffId = ?) AND LOWER(role) NOT IN ('root','super_admin','member','student','candidate') LIMIT 1");
    $stmt->execute([$instId, $trainerId, $trainerId, $trainerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $role = oxyfitPlatformUserRole($row);
    if (!in_array($role, ['staff', 'branch_manager'], true)) return null;
    $status = strtolower(trim((string)($row['status'] ?? 'active')));
    if ($status !== '' && !in_array($status, ['active', 'enabled', '1', 'true'], true)) return null;
    return $row;
}

function oxyfitPtLogAudit(PDO $db, string $instId, ?string $branchId, string $entityType, string $entityId, string $action, array $user, array $details = []): void {
    try {
        $db->prepare("INSERT INTO pt_audit_log (id, institutionId, branchId, entityType, entityId, action, actorId, actorName, actorRole, detailsJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('ptaud'), $instId, $branchId, $entityType, $entityId, $action,
                $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? 'system'), $user['role'] ?? '',
                json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('c')
            ]);
    } catch (Throwable $e) {
        error_log('[PTAudit] ' . $e->getMessage());
    }
    logAudit('pt', $action, $entityType, $entityId, "PT {$action} on {$entityType} {$entityId}.", $details, $user, $instId, $branchId);
}

function oxyfitPtAddHistory(PDO $db, array $assignment, string $action, string $note, array $user): void {
    try {
        $db->prepare("INSERT INTO pt_assignment_history (id, assignmentId, institutionId, branchId, action, note, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('ptah'),
                (string)($assignment['id'] ?? ''),
                (string)($assignment['institutionId'] ?? 'inst_default'),
                $assignment['branchId'] ?? null,
                $action,
                oxyfitSafeText($note, 500),
                (string)($user['id'] ?? ''),
                (string)($user['name'] ?? ($user['username'] ?? 'system')),
                (string)($user['role'] ?? ''),
                date('c'),
            ]);
    } catch (Throwable $e) {
        error_log('[PTAssignmentHistory] ' . $e->getMessage());
    }
}

function oxyfitPtCanAccessAssignment(PDO $db, array $user, array $assignment, bool $write = false): bool {
    $instId = (string)($assignment['institutionId'] ?? 'inst_default');
    $role = oxyfitPlatformUserRole($user);
    if (isRootUser($user)) return true;
    if ((string)($user['institutionId'] ?? 'inst_default') !== $instId) return false;
    if ($role === 'member') {
        $ids = oxyfitPtMemberIdentifiers($db, $user);
        return !$write && in_array((string)($assignment['memberId'] ?? ''), $ids, true);
    }
    if ($role === 'staff') {
        // Trainers can only ever reach members explicitly assigned to them.
        return (string)($assignment['trainerId'] ?? '') === (string)($user['id'] ?? '');
    }
    if (in_array($role, ['admin', 'global_manager', 'branch_manager'], true)) {
        return oxyfitPlatformCanAccessBranch($user, $instId, $assignment['branchId'] ?? null);
    }
    return false;
}

function oxyfitPtAssignmentDto(array $row): array {
    return [
        'id' => $row['id'],
        'institutionId' => $row['institutionId'],
        'branchId' => $row['branchId'],
        'memberId' => $row['memberId'],
        'memberName' => $row['memberName'] ?? '',
        'memberUserId' => $row['memberUserId'] ?? null,
        'trainerId' => $row['trainerId'],
        'trainerName' => $row['trainerName'] ?? '',
        'assignmentType' => $row['assignmentType'] ?? 'individual',
        'groupName' => $row['groupName'] ?? '',
        'startDate' => $row['startDate'] ?? '',
        'endDate' => $row['endDate'] ?? '',
        'status' => $row['status'] ?? 'active',
        'notes' => $row['notes'] ?? '',
        'assignedBy' => $row['assignedBy'] ?? '',
        'createdAt' => $row['createdAt'] ?? '',
        'updatedAt' => $row['updatedAt'] ?? '',
    ];
}

function oxyfitPtTimeValid(string $t): bool {
    return (bool)preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $t);
}

function oxyfitPtCanEditAssignmentWork(PDO $db, array $user, array $assignment, ?string $trainerId = null): bool {
    if (isRootUser($user)) return true;
    if ((string)($assignment['trainerId'] ?? '') !== (string)($user['id'] ?? '')) return false;
    return oxyfitPtCanAccessAssignment($db, $user, $assignment, true);
}

function oxyfitHandlePtRoutes(PDO $db, string $path, string $method): void {
    if ($path === '/pt/overview' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied for your role.', 403);
        $role = oxyfitPlatformUserRole($user);
        if ($role === 'member' && isMemberPortalRole($user['role'] ?? '')) {
            oxyfitAssertMemberApprovalActive($user, 'access Personal Training');
        }
        $reqInst = trim((string)($_GET['institutionId'] ?? ''));
        $instForLists = isRootUser($user) && $reqInst !== '' && strtolower($reqInst) !== 'all' ? $reqInst : (string)($user['institutionId'] ?? 'inst_default');
        $allowMultiple = oxyfitPtTenantAllowsMultipleTrainers($db, $instForLists);
        $where = [];
        $params = [];
        if ($role === 'member') {
            $ids = oxyfitPtMemberIdentifiers($db, $user);
            if (empty($ids)) { $where[] = '1=0'; }
            else {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $where[] = "memberId IN ($in)";
                foreach ($ids as $x) $params[] = $x;
            }
        } else {
            if (isRootUser($user)) {
                if ($reqInst !== '' && strtolower($reqInst) !== 'all') { $where[] = 'institutionId = ?'; $params[] = $reqInst; }
            } else {
                $where[] = 'institutionId = ?';
                $params[] = (string)($user['institutionId'] ?? 'inst_default');
            }
            if ($role === 'staff') {
                $where[] = 'trainerId = ?';
                $params[] = (string)$user['id'];
            } elseif (in_array($role, ['branch_manager'], true) || (!oxyfitPlatformIsTenantWide($user) && $role !== 'root')) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $where[] = '1=0';
                    else {
                        $in = implode(',', array_fill(0, count($allowed), '?'));
                        $where[] = "branchId IN ($in)";
                        foreach ($allowed as $b) $params[] = $b;
                    }
                }
            }
        }
        $sql = "SELECT * FROM pt_assignments" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, startDate DESC, createdAt DESC LIMIT 500";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $assignmentRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $assignments = array_map('oxyfitPtAssignmentDto', $assignmentRows);

        $assignedTrainerIds = [];
        $assignedMemberIds = [];
        foreach ($assignmentRows as $ar) {
            $assignedTrainerIds[] = (string)$ar['trainerId'];
            $assignedMemberIds[] = (string)$ar['memberId'];
        }
        $assignedTrainerIds = array_values(array_unique(array_filter($assignedTrainerIds)));
        $assignedMemberIds = array_values(array_unique(array_filter($assignedMemberIds)));

        // Trainers are never exposed as a full directory. Managers receive eligible
        // trainers for assignment (scoped to branch/tenant); Staff trainers get only
        // themselves; members get only trainers explicitly assigned to them with a
        // limited public profile.
        $trainers = [];
        if ($role === 'member') {
            foreach ($assignedTrainerIds as $tid) {
                $tRow = oxyfitPtLoadTrainer($db, $instForLists, $tid);
                if (!$tRow) continue;
                $trainerAssignments = array_values(array_filter($assignmentRows, static fn($a) => (string)$a['trainerId'] === (string)$tRow['id']));
                $tDto = oxyfitPtTrainerDto($tRow, oxyfitPtLoadTrainerProfile($db, $instForLists, (string)$tRow['id']), false);
                $tDto['programmes'] = array_values(array_unique(array_map(static fn($a) => (string)($a['assignmentType'] ?? 'individual'), $trainerAssignments)));
                $tDto['assignmentStatuses'] = array_values(array_unique(array_map(static fn($a) => (string)($a['status'] ?? 'active'), $trainerAssignments)));
                $trainers[] = $tDto;
            }
        } elseif ($role === 'staff') {
            $selfStmt = $db->prepare("SELECT id, username, name, email, role, branchId, status, designation, staffId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
            $selfStmt->execute([(string)$user['id'], $instForLists]);
            $selfRow = $selfStmt->fetch(PDO::FETCH_ASSOC);
            if ($selfRow) $trainers[] = oxyfitPtTrainerDto($selfRow, oxyfitPtLoadTrainerProfile($db, $instForLists, (string)$selfRow['id']), true);
        } else {
            $trainerWhere = "institutionId = ? AND (LOWER(role) IN ('staff','branch_manager') OR LOWER(role) IN (SELECT roleKey FROM custom_roles WHERE institutionId = ? AND baseRole = 'staff' AND status = 'active')) AND LOWER(COALESCE(status,'active')) = 'active'";
            $tParams = [$instForLists, $instForLists];
            if (!isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $trainerWhere .= ' AND 1=0';
                    else {
                        $in = implode(',', array_fill(0, count($allowed), '?'));
                        $trainerWhere .= " AND (branchId IN ($in))";
                        foreach ($allowed as $b) $tParams[] = $b;
                    }
                }
            }
            $tStmt = $db->prepare("SELECT id, username, name, email, role, branchId, status, designation, staffId FROM users WHERE {$trainerWhere} ORDER BY name ASC LIMIT 300");
            $tStmt->execute($tParams);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $trainers[] = oxyfitPtTrainerDto($tr, oxyfitPtLoadTrainerProfile($db, $instForLists, (string)$tr['id']), true);
            }
        }

        $members = [];
        if ($role === 'staff') {
            // Instructor roster = only members with an assignment to this trainer.
            if (!empty($assignedMemberIds)) {
                $in = implode(',', array_fill(0, count($assignedMemberIds), '?'));
                $mStmt = $db->prepare("SELECT id, studentId, name, branchId, accountStatus FROM students WHERE institutionId = ? AND (studentId IN ($in) OR id IN ($in)) ORDER BY name ASC LIMIT 500");
                $mStmt->execute(array_merge([$instForLists], $assignedMemberIds, $assignedMemberIds));
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) $members[] = oxyfitPtMemberLimitedDto($mr);
            }
        } elseif ($role !== 'member' && oxyfitPtCanManage($user)) {
            $mWhere = 'institutionId = ?';
            $mParams = [$instForLists];
            if (!isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $mWhere .= ' AND 1=0';
                    else {
                        $in = implode(',', array_fill(0, count($allowed), '?'));
                        $mWhere .= " AND branchId IN ($in)";
                        foreach ($allowed as $b) $mParams[] = $b;
                    }
                }
            }
            $mStmt = $db->prepare("SELECT id, studentId, name, branchId, accountStatus FROM students WHERE {$mWhere} ORDER BY name ASC LIMIT 1000");
            $mStmt->execute($mParams);
            foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) $members[] = oxyfitPtMemberLimitedDto($mr);
        }

        $availability = [];
        if ($role === 'staff') {
            $avStmt = $db->prepare("SELECT * FROM pt_trainer_availability WHERE institutionId = ? AND trainerId = ? ORDER BY CASE dayOfWeek WHEN 'Mon' THEN 1 WHEN 'Tue' THEN 2 WHEN 'Wed' THEN 3 WHEN 'Thu' THEN 4 WHEN 'Fri' THEN 5 WHEN 'Sat' THEN 6 WHEN 'Sun' THEN 7 ELSE 8 END, startTime ASC");
            $avStmt->execute([$instForLists, (string)$user['id']]);
            $availability = $avStmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($role === 'member') {
            // Members see availability only for their assigned trainers.
            if (!empty($assignedTrainerIds)) {
                $in = implode(',', array_fill(0, count($assignedTrainerIds), '?'));
                $avStmt = $db->prepare("SELECT id, trainerId, dayOfWeek, startTime, endTime, maxClients, isActive FROM pt_trainer_availability WHERE institutionId = ? AND trainerId IN ($in) AND COALESCE(isActive, 1) = 1 ORDER BY CASE dayOfWeek WHEN 'Mon' THEN 1 WHEN 'Tue' THEN 2 WHEN 'Wed' THEN 3 WHEN 'Thu' THEN 4 WHEN 'Fri' THEN 5 WHEN 'Sat' THEN 6 WHEN 'Sun' THEN 7 ELSE 8 END, startTime ASC");
                $avStmt->execute(array_merge([$instForLists], $assignedTrainerIds));
                $availability = $avStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } else {
            $aWhere = ['institutionId = ?'];
            $aParams = [$instForLists];
            if (!isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $aWhere[] = '1=0';
                    else {
                        $in = implode(',', array_fill(0, count($allowed), '?'));
                        $aWhere[] = "branchId IN ($in)";
                        foreach ($allowed as $b) $aParams[] = $b;
                    }
                }
            }
            $avStmt = $db->prepare("SELECT * FROM pt_trainer_availability WHERE " . implode(' AND ', $aWhere) . " ORDER BY CASE dayOfWeek WHEN 'Mon' THEN 1 WHEN 'Tue' THEN 2 WHEN 'Wed' THEN 3 WHEN 'Thu' THEN 4 WHEN 'Fri' THEN 5 WHEN 'Sat' THEN 6 WHEN 'Sun' THEN 7 ELSE 8 END, startTime ASC");
            $avStmt->execute($aParams);
            $availability = $avStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $workload = [];
        if (oxyfitPtCanManage($user)) {
            try {
                $wBranchSql = '';
                $wBranchParams = [];
                if (!isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                    $allowed = getScopedBranchIds($user, $db);
                    if ($allowed !== null) {
                        if (empty($allowed)) { $wBranchSql = ' AND 1=0'; }
                        else {
                            $wBranchSql = ' AND branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
                            $wBranchParams = array_values($allowed);
                        }
                    }
                }
                $wStmt = $db->prepare("SELECT trainerId, COUNT(*) AS activeAssignments FROM pt_assignments WHERE institutionId = ? AND status = 'active'{$wBranchSql} GROUP BY trainerId");
                $wStmt->execute(array_merge([$instForLists], $wBranchParams));
                foreach ($wStmt->fetchAll(PDO::FETCH_ASSOC) as $w) {
                    $workload[$w['trainerId']] = ['activeAssignments' => (int)$w['activeAssignments'], 'upcomingSessions' => 0];
                }
                $sStmt = $db->prepare("SELECT trainerId, COUNT(*) AS upcoming FROM pt_sessions WHERE institutionId = ? AND status = 'scheduled' AND sessionDate >= ?{$wBranchSql} GROUP BY trainerId");
                $sStmt->execute(array_merge([$instForLists, date('Y-m-d')], $wBranchParams));
                foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                    if (!isset($workload[$s['trainerId']])) $workload[$s['trainerId']] = ['activeAssignments' => 0, 'upcomingSessions' => 0];
                    $workload[$s['trainerId']]['upcomingSessions'] = (int)$s['upcoming'];
                }
            } catch (Throwable $e) {}
        }

        jsonResponse([
            'success' => true,
            'role' => $role,
            'canManage' => oxyfitPtCanManage($user),
            'canManageWork' => (in_array($role, ['root', 'admin', 'global_manager', 'branch_manager', 'staff'], true) || hasPermission($user, 'pt', 'edit')),
            'allowMultipleTrainers' => $allowMultiple,
            'assignments' => $assignments,
            'trainers' => $trainers,
            'members' => $members,
            'availability' => $availability,
            'workload' => $workload,
            'assignmentTypes' => ['individual', 'group'],
        ]);
    }

    if ($path === '/pt/assignments') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id !== '') {
                $stmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
                $stmt->execute([$id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) jsonError('Assignment not found.', 404);
                if (!oxyfitPtCanAccessAssignment($db, $user, $row, false)) jsonError('403 Forbidden. Assignment access denied.', 403);
                $hStmt = $db->prepare("SELECT * FROM pt_assignment_history WHERE assignmentId = ? ORDER BY createdAt DESC, id DESC");
                $hStmt->execute([$row['id']]);
                jsonResponse(['success' => true, 'assignment' => oxyfitPtAssignmentDto($row), 'history' => $hStmt->fetchAll(PDO::FETCH_ASSOC)]);
            }
            $where = [];
            $params = [];
            $role = oxyfitPlatformUserRole($user);
            if ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if (empty($ids)) $where[] = '1=0';
                else {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $where[] = "memberId IN ($in)";
                    foreach ($ids as $x) $params[] = $x;
                }
            } else {
                if (!isRootUser($user)) { $where[] = 'institutionId = ?'; $params[] = (string)($user['institutionId'] ?? 'inst_default'); }
                else { $reqInst = trim((string)($_GET['institutionId'] ?? '')); if ($reqInst !== '' && strtolower($reqInst) !== 'all') { $where[] = 'institutionId = ?'; $params[] = $reqInst; } }
                if ($role === 'staff') { $where[] = 'trainerId = ?'; $params[] = (string)$user['id']; }
                else {
                    if (!oxyfitPlatformIsTenantWide($user)) {
                        $allowed = getScopedBranchIds($user, $db);
                        if ($allowed !== null) {
                            if (empty($allowed)) $where[] = '1=0';
                            else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                        }
                    }
                }
            }
            $stmt = $db->prepare("SELECT * FROM pt_assignments" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY createdAt DESC LIMIT 500");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'assignments' => array_map('oxyfitPtAssignmentDto', $stmt->fetchAll(PDO::FETCH_ASSOC))]);
        }

        if ($method === 'POST') {
            $user = requireAuth();
            if (!oxyfitPtCanManage($user)) jsonError('403 Forbidden. Only authorised managers can assign trainers.', 403);
            $body = getJsonBody();
            $instId = oxyfitPlatformResolveInstitutionId($db, $user, $body['institutionId'] ?? null, false) ?: (string)($user['institutionId'] ?? 'inst_default');
            if (!isRootUser($user)) $instId = (string)($user['institutionId'] ?? 'inst_default');
            $memberRef = trim((string)($body['memberId'] ?? ($body['studentId'] ?? '')));
            $trainerRef = trim((string)($body['trainerId'] ?? ($body['trainer'] ?? '')));
            if ($memberRef === '' || $trainerRef === '') jsonError('Member and trainer are required.', 400);
            $member = oxyfitPtLoadMember($db, $instId, $memberRef);
            if (!$member) jsonError('Member not found in this organisation.', 404);
            if (!oxyfitPlatformCanAccessBranch($user, $instId, $member['branchId'])) jsonError('403 Forbidden. Member belongs to a branch you cannot access.', 403);
            $trainer = oxyfitPtLoadTrainer($db, $instId, $trainerRef);
            if (!$trainer) jsonError('Trainer not found or is not eligible for Personal Training.', 404);
            if (!oxyfitPlatformCanAccessBranch($user, $instId, $trainer['branchId'])) jsonError('403 Forbidden. Trainer belongs to a branch you cannot access.', 403);
            // Business rule: a trainer cannot receive a new active client while required prior
            // session confirmations are pending. Managers may override with a documented reason.
            $gate = oxyfitPtTrainerPendingGate($db, (string)$trainer['id'], $instId);
            if (!empty($gate['blocked'])) {
                $override = !empty($body['overridePendingConfirmations']);
                $overrideReason = oxyfitSafeText($body['overrideReason'] ?? '', 500);
                if ($override && mb_strlen(trim($overrideReason)) < 5) jsonError('An override reason (at least 5 characters) is required to assign a trainer with pending confirmations.', 400);
                if (!$override) {
                    jsonResponse([
                        'success' => false,
                        'error' => $gate['message'],
                        'code' => 'trainer_pending_confirmations',
                        'pendingCount' => $gate['pendingCount'],
                        'canOverride' => true,
                    ], 409);
                }
                logAudit('pt', 'trainer_gate_override', 'user', (string)$trainer['id'], "Manager override: assigned new client to {$trainer['name']} with {$gate['pendingCount']} pending PT confirmation(s).", ['pendingCount' => $gate['pendingCount'], 'reason' => $overrideReason], $user, $instId, (string)($trainer['branchId'] ?? null));
            }
            $type = strtolower(trim((string)($body['assignmentType'] ?? 'individual')));
            if (!in_array($type, ['individual', 'group'], true)) $type = 'individual';
            $groupName = oxyfitSafeText($body['groupName'] ?? '', 120);
            $startDate = trim((string)($body['startDate'] ?? date('Y-m-d')));
            if (!oxyfitPtValidDate($startDate)) jsonError('Start date must be a valid YYYY-MM-DD date.', 400);
            $endDate = trim((string)($body['endDate'] ?? ''));
            if ($endDate !== '' && (!oxyfitPtValidDate($endDate) || $endDate < $startDate)) jsonError('End date must be a valid date on or after the start date.', 400);
            $notes = oxyfitSafeText($body['notes'] ?? '', 2000);
            $dup = $db->prepare("SELECT id FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND trainerId = ? AND status = 'active' LIMIT 1");
            $dup->execute([$instId, $member['studentId'] ?: $member['id'], $trainer['id']]);
            if ($dup->fetchColumn()) jsonError('This member already has an active Personal Training assignment with this trainer.', 409);
            if (!oxyfitPtTenantAllowsMultipleTrainers($db, $instId)) {
                $existingActive = $db->prepare("SELECT COUNT(*) FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND status = 'active'");
                $existingActive->execute([$instId, $member['studentId'] ?: $member['id']]);
                if ((int)$existingActive->fetchColumn() > 0) {
                    jsonError('This member already has an active Personal Training trainer. Multiple simultaneous trainers are disabled for this organisation.', 409);
                }
            }
            $memberUserId = null;
            try {
                $uStmt = $db->prepare("SELECT id FROM users WHERE institutionId = ? AND LOWER(COALESCE(role,'')) = 'member' AND (linkedStudentId = ? OR linkedStudentId = ?) LIMIT 1");
                $uStmt->execute([$instId, $member['studentId'], $member['id']]);
                $memberUserId = $uStmt->fetchColumn() ?: null;
            } catch (Throwable $e) {}
            $id = generateUuid('pta');
            $now = date('c');
            $branchId = $member['branchId'] ?: ($trainer['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
            $db->prepare("INSERT INTO pt_assignments (id, institutionId, branchId, memberId, memberName, memberUserId, trainerId, trainerName, assignmentType, groupName, startDate, endDate, status, notes, assignedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?)")
                ->execute([$id, $instId, $branchId, $member['studentId'] ?: $member['id'], $member['name'], $memberUserId, $trainer['id'], $trainer['name'], $type, $groupName !== '' ? $groupName : null, $startDate, $endDate !== '' ? $endDate : null, $notes, $user['username'] ?? ($user['id'] ?? ''), $now, $now]);
            $db->prepare("INSERT INTO pt_assignment_history (id, assignmentId, institutionId, branchId, action, note, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, ?, 'assigned', ?, ?, ?, ?, ?)")
                ->execute([generateUuid('ptah'), $id, $instId, $branchId, "Assigned {$member['name']} to {$trainer['name']} ({$type})", $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? ''), $user['role'] ?? '', $now]);
            $db->prepare("INSERT INTO pt_member_profiles (id, institutionId, branchId, assignmentId, memberId, trainerId, goalsJson, assessmentsJson, medicalNotes, trainerNotes, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, '[]', '[]', '', '', ?, ?, ?)")
                ->execute([generateUuid('ptp'), $instId, $branchId, $id, $member['studentId'] ?: $member['id'], $trainer['id'], $user['id'] ?? '', $now, $now]);
            oxyfitPtLogAudit($db, $instId, $branchId, 'assignment', $id, 'assigned', $user, ['memberId' => $member['studentId'] ?: $member['id'], 'trainerId' => $trainer['id'], 'type' => $type]);
            oxyfitPlatformNotify($db, $instId, $branchId, (string)($trainer['email'] ?? ''), (string)$trainer['name'], 'New Personal Training assignment', '<p>' . htmlspecialchars($member['name'], ENT_QUOTES, 'UTF-8') . ' has been assigned to you for Personal Training from ' . htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8') . '.</p>', 'pt_assignment', ['assignmentId' => $id]);
            oxyfitPlatformNotify($db, $instId, $branchId, (string)($member['email'] ?? ''), (string)$member['name'], 'Personal Training trainer assigned', '<p>Your Personal Training trainer is ' . htmlspecialchars($trainer['name'], ENT_QUOTES, 'UTF-8') . ' starting ' . htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8') . '.</p>', 'pt_assignment', ['assignmentId' => $id]);
            $saved = $db->prepare("SELECT * FROM pt_assignments WHERE id = ?");
            $saved->execute([$id]);
            jsonResponse(['success' => true, 'assignment' => oxyfitPtAssignmentDto($saved->fetch(PDO::FETCH_ASSOC)), 'message' => 'Trainer assigned successfully.']);
        }

        if ($method === 'PUT') {
            $user = requireAuth();
            if (!oxyfitPtCanManage($user)) jsonError('403 Forbidden. Only authorised managers can update assignments.', 403);
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('Assignment ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Assignment not found.', 404);
            if (!oxyfitPtCanAccessAssignment($db, $user, $row, true)) jsonError('403 Forbidden. Assignment access denied.', 403);
            $status = strtolower(trim((string)($body['status'] ?? $row['status'])));
            if (!in_array($status, ['active', 'paused', 'completed', 'cancelled'], true)) jsonError('Invalid assignment status.', 400);
            $endDate = array_key_exists('endDate', $body) ? trim((string)$body['endDate']) : (string)($row['endDate'] ?? '');
            if ($endDate !== '' && !oxyfitPtValidDate($endDate)) jsonError('End date must be a valid YYYY-MM-DD date.', 400);
            $notes = array_key_exists('notes', $body) ? oxyfitSafeText($body['notes'], 2000) : (string)($row['notes'] ?? '');
            $newTrainerId = (string)$row['trainerId'];
            $newTrainerName = (string)($row['trainerName'] ?? '');
            if (!empty($body['trainerId']) && (string)$body['trainerId'] !== (string)$row['trainerId']) {
                $trainer = oxyfitPtLoadTrainer($db, (string)$row['institutionId'], (string)$body['trainerId']);
                if (!$trainer) jsonError('New trainer not found or not eligible.', 404);
                if (!oxyfitPlatformCanAccessBranch($user, (string)$row['institutionId'], $trainer['branchId'])) jsonError('403 Forbidden. Trainer branch access denied.', 403);
                if ($status === 'active') {
                    $gate = oxyfitPtTrainerPendingGate($db, (string)$trainer['id'], (string)$row['institutionId']);
                    if (!empty($gate['blocked']) && empty($body['overridePendingConfirmations'])) {
                        jsonResponse([
                            'success' => false,
                            'error' => $gate['message'],
                            'code' => 'trainer_pending_confirmations',
                            'pendingCount' => $gate['pendingCount'],
                            'canOverride' => true,
                        ], 409);
                    }
                    if (!empty($gate['blocked'])) {
                        $overrideReason = oxyfitSafeText($body['overrideReason'] ?? '', 500);
                        if (mb_strlen(trim($overrideReason)) < 5) jsonError('An override reason (at least 5 characters) is required to assign a trainer with pending confirmations.', 400);
                        logAudit('pt', 'trainer_gate_override', 'user', (string)$trainer['id'], "Manager override: reassigned client to {$trainer['name']} with {$gate['pendingCount']} pending PT confirmation(s).", ['pendingCount' => $gate['pendingCount'], 'reason' => $overrideReason, 'assignmentId' => $row['id']], $user, (string)$row['institutionId'], (string)($trainer['branchId'] ?? null));
                    }
                }
                if ($status === 'active') {
                    $dup = $db->prepare("SELECT id FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND trainerId = ? AND status = 'active' AND id <> ? LIMIT 1");
                    $dup->execute([$row['institutionId'], $row['memberId'], $trainer['id'], $row['id']]);
                    if ($dup->fetchColumn()) jsonError('This member already has an active Personal Training assignment with that trainer.', 409);
                    if (!oxyfitPtTenantAllowsMultipleTrainers($db, (string)$row['institutionId'])) {
                        $otherActive = $db->prepare("SELECT id FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND status = 'active' AND id <> ? AND id <> ? LIMIT 1");
                        $otherActive->execute([$row['institutionId'], $row['memberId'], $row['id'], $newTrainerId]);
                        if ($otherActive->fetchColumn()) {
                            jsonError('Multiple simultaneous trainers are disabled for this organisation. End the other active assignment first.', 409);
                        }
                    }
                }
                $newTrainerId = $trainer['id'];
                $newTrainerName = $trainer['name'];
                try {
                    $db->prepare("UPDATE pt_member_profiles SET trainerId = ?, updatedAt = ? WHERE assignmentId = ?")->execute([$newTrainerId, date('c'), $row['id']]);
                } catch (Throwable $e) {}
            }
            $now = date('c');
            $db->prepare("UPDATE pt_assignments SET trainerId = ?, trainerName = ?, status = ?, endDate = ?, notes = ?, updatedAt = ? WHERE id = ?")
                ->execute([$newTrainerId, $newTrainerName, $status, $endDate !== '' ? $endDate : null, $notes, $now, $row['id']]);
            $changes = [];
            if ($newTrainerId !== (string)$row['trainerId']) $changes[] = "trainer changed to {$newTrainerName}";
            if ($status !== (string)$row['status']) $changes[] = "status {$row['status']} → {$status}";
            if ($changes) {
                $db->prepare("INSERT INTO pt_assignment_history (id, assignmentId, institutionId, branchId, action, note, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, ?, 'updated', ?, ?, ?, ?, ?)")
                    ->execute([generateUuid('ptah'), $row['id'], $row['institutionId'], $row['branchId'], implode('; ', $changes), $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? ''), $user['role'] ?? '', $now]);
            }
            oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], 'assignment', $row['id'], 'updated', $user, ['changes' => $changes, 'status' => $status]);
            if ($status === 'completed' || $status === 'cancelled') {
                oxyfitPlatformNotify($db, $row['institutionId'], $row['branchId'], (string)($body['notifyEmail'] ?? ''), 'Member', 'Personal Training assignment ' . $status, '<p>The Personal Training assignment for ' . htmlspecialchars((string)$row['memberName'], ENT_QUOTES, 'UTF-8') . ' is now ' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . '.</p>', 'pt_assignment');
            }
            $saved = $db->prepare("SELECT * FROM pt_assignments WHERE id = ?");
            $saved->execute([$row['id']]);
            jsonResponse(['success' => true, 'assignment' => oxyfitPtAssignmentDto($saved->fetch(PDO::FETCH_ASSOC)), 'message' => 'Assignment updated.']);
        }
    }

    if ($path === '/pt/availability') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
            $role = oxyfitPlatformUserRole($user);
            $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
            $trainerId = trim((string)($_GET['trainerId'] ?? ''));
            if ($role === 'staff') $trainerId = (string)$user['id'];
            if ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                $assigned = [];
                if (!empty($ids)) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $aq = $db->prepare("SELECT DISTINCT trainerId FROM pt_assignments WHERE institutionId = ? AND memberId IN ($in)");
                    $aq->execute(array_merge([$instId], $ids));
                    $assigned = array_map('strval', $aq->fetchAll(PDO::FETCH_COLUMN));
                }
                if ($trainerId !== '' && !in_array($trainerId, $assigned, true)) jsonError('403 Forbidden. You can only view availability for your assigned trainers.', 403);
                if (empty($assigned)) jsonResponse(['success' => true, 'availability' => []]);
                $in = implode(',', array_fill(0, count($assigned), '?'));
                $stmt = $db->prepare("SELECT id, trainerId, dayOfWeek, startTime, endTime, maxClients, isActive FROM pt_trainer_availability WHERE institutionId = ? AND trainerId IN ($in) AND COALESCE(isActive, 1) = 1 ORDER BY dayOfWeek, startTime");
                $stmt->execute(array_merge([$instId], $assigned));
                jsonResponse(['success' => true, 'availability' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            }
            $where = ['institutionId = ?'];
            $params = [$instId];
            if ($trainerId !== '') { $where[] = 'trainerId = ?'; $params[] = $trainerId; }
            if (!isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $where[] = '1=0';
                    else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                }
            } elseif (!isRootUser($user) && $role === 'branch_manager') {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $where[] = '1=0';
                    else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                }
            }
            $stmt = $db->prepare("SELECT * FROM pt_trainer_availability WHERE " . implode(' AND ', $where) . " ORDER BY dayOfWeek, startTime");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'availability' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            $body = getJsonBody();
            $actorIsTrainer = oxyfitPlatformUserRole($user) === 'staff';
            if (!$actorIsTrainer && !oxyfitPtCanManage($user)) jsonError('403 Forbidden. Only trainers or managers can manage availability.', 403);
            if (!empty($body['delete']) && !empty($body['id'])) {
                $stmt = $db->prepare("SELECT * FROM pt_trainer_availability WHERE id = ? LIMIT 1");
                $stmt->execute([(string)$body['id']]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) jsonError('Availability slot not found.', 404);
                if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) jsonError('403 Forbidden. Cross-tenant access denied.', 403);
                if ($actorIsTrainer && (string)$row['trainerId'] !== (string)$user['id']) jsonError('403 Forbidden. You can only change your own availability.', 403);
                if (!$actorIsTrainer && !oxyfitPlatformCanAccessBranch($user, $row['institutionId'], $row['branchId'])) jsonError('403 Forbidden. Branch access denied.', 403);
                $db->prepare("DELETE FROM pt_trainer_availability WHERE id = ?")->execute([$row['id']]);
                oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], 'availability', $row['id'], 'deleted', $user, []);
                jsonResponse(['success' => true, 'message' => 'Availability slot removed.']);
            }
            $instId = isRootUser($user) ? (trim((string)($body['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
            $trainerId = $actorIsTrainer ? (string)$user['id'] : trim((string)($body['trainerId'] ?? ''));
            if ($trainerId === '') jsonError('Trainer is required.', 400);
            $trainer = oxyfitPtLoadTrainer($db, $instId, $trainerId);
            if (!$trainer) jsonError('Trainer not found.', 404);
            if (!$actorIsTrainer && !oxyfitPlatformCanAccessBranch($user, $instId, $trainer['branchId'])) jsonError('403 Forbidden. Trainer branch access denied.', 403);
            $day = oxyfitSafeText($body['dayOfWeek'] ?? '', 12);
            $dayMap = ['mon' => 'Mon', 'monday' => 'Mon', 'tue' => 'Tue', 'tuesday' => 'Tue', 'wed' => 'Wed', 'wednesday' => 'Wed', 'thu' => 'Thu', 'thursday' => 'Thu', 'fri' => 'Fri', 'friday' => 'Fri', 'sat' => 'Sat', 'saturday' => 'Sat', 'sun' => 'Sun', 'sunday' => 'Sun', '0' => 'Sun', '1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat'];
            $day = $dayMap[strtolower(trim((string)($body['dayOfWeek'] ?? '')))] ?? $day;
            if (!in_array($day, ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], true)) jsonError('Day of week must be Mon–Sun.', 400);
            $start = trim((string)($body['startTime'] ?? ''));
            $end = trim((string)($body['endTime'] ?? ''));
            if (!oxyfitPtTimeValid($start) || !oxyfitPtTimeValid($end) || $end <= $start) jsonError('Start and end times must be valid (HH:MM) and end after start.', 400);
            $maxClients = max(1, min(100, (int)($body['maxClients'] ?? 1)));
            $branchId = $trainer['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId);
            $id = generateUuid('ptav');
            $now = date('c');
            $db->prepare("INSERT INTO pt_trainer_availability (id, institutionId, branchId, trainerId, dayOfWeek, startTime, endTime, maxClients, isActive, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)")
                ->execute([$id, $instId, $branchId, $trainer['id'], $day, $start, $end, $maxClients, $now, $now]);
            oxyfitPtLogAudit($db, $instId, $branchId, 'availability', $id, 'created', $user, ['trainerId' => $trainer['id'], 'day' => $day, 'start' => $start, 'end' => $end]);
            jsonResponse(['success' => true, 'id' => $id, 'message' => 'Availability saved.']);
        }
    }

    if ($path === '/pt/settings') {
        $user = requireAuth();
        if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            jsonResponse(['success' => true, 'settings' => ['allowMultipleTrainers' => oxyfitPtTenantAllowsMultipleTrainers($db, $instId)]]);
        }
        if ($method === 'PUT' || $method === 'POST') {
            if (!oxyfitPtCanManage($user)) jsonError('403 Forbidden. Only authorised managers can change Personal Training settings.', 403);
            $body = getJsonBody();
            $allow = filter_var($body['allowMultipleTrainers'] ?? false, FILTER_VALIDATE_BOOLEAN) === true;
            $now = date('c');
            try {
                $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'ptTenantSettings' LIMIT 1");
                $stmt->execute();
                $all = json_decode((string)$stmt->fetchColumn(), true);
                if (!is_array($all)) $all = [];
                $all[$instId] = ['allowMultipleTrainers' => $allow, 'updatedAt' => $now, 'updatedBy' => (string)($user['id'] ?? '')];
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                $sql = $driver === 'mysql'
                    ? "REPLACE INTO config (`key`, `value`) VALUES ('ptTenantSettings', ?)"
                    : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('ptTenantSettings', ?)";
                $db->prepare($sql)->execute([json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                oxyfitPtLogAudit($db, $instId, null, 'settings', $instId, 'updated', $user, ['allowMultipleTrainers' => $allow]);
            } catch (Throwable $e) {
                jsonError('Could not save Personal Training settings.', 500);
            }
            jsonResponse(['success' => true, 'settings' => ['allowMultipleTrainers' => $allow], 'message' => 'Personal Training settings saved.']);
        }
    }

    if ($path === '/pt/trainer-profile') {
        $user = requireAuth();
        if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
        $role = oxyfitPlatformUserRole($user);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $trainerId = trim((string)($_GET['trainerId'] ?? ''));
            if ($role === 'staff') $trainerId = (string)$user['id'];
            if ($role === 'member') {
                if ($trainerId === '') jsonError('Trainer is required.', 400);
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                $found = false;
                if (!empty($ids)) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $aq = $db->prepare("SELECT COUNT(*) FROM pt_assignments WHERE institutionId = ? AND trainerId = ? AND memberId IN ($in)");
                    $aq->execute(array_merge([$instId, $trainerId], $ids));
                    $found = (int)$aq->fetchColumn() > 0;
                }
                if (!$found) jsonError('403 Forbidden. You can only view profiles of trainers assigned to you.', 403);
            } elseif ($trainerId === '') {
                $trainerId = (string)$user['id'];
            }
            $tRow = oxyfitPtLoadTrainer($db, $instId, $trainerId);
            if (!$tRow) jsonError('Trainer not found.', 404);
            if (!isRootUser($user) && $role !== 'member' && !oxyfitPlatformCanAccessBranch($user, $instId, $tRow['branchId'])) {
                jsonError('403 Forbidden. Branch access denied.', 403);
            }
            $profile = oxyfitPtLoadTrainerProfile($db, $instId, (string)$tRow['id']);
            jsonResponse(['success' => true, 'trainer' => oxyfitPtTrainerDto($tRow, $profile, oxyfitPtCanManage($user) || (string)$tRow['id'] === (string)$user['id']), 'profile' => $profile]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $body = getJsonBody();
            $trainerId = $role === 'staff' ? (string)$user['id'] : trim((string)($body['trainerId'] ?? ''));
            if ($trainerId === '') jsonError('Trainer is required.', 400);
            $tRow = oxyfitPtLoadTrainer($db, $instId, $trainerId);
            if (!$tRow) jsonError('Trainer not found.', 404);
            if ($role === 'member') jsonError('403 Forbidden. Members cannot edit trainer profiles.', 403);
            if (!isRootUser($user) && $role !== 'staff' && !oxyfitPtCanManage($user)) jsonError('403 Forbidden. Trainer profile edit denied.', 403);
            if ($role !== 'staff' && !isRootUser($user) && !oxyfitPlatformCanAccessBranch($user, $instId, $tRow['branchId'])) jsonError('403 Forbidden. Branch access denied.', 403);
            $designation = oxyfitSafeText($body['designation'] ?? '', 120);
            $qualifications = oxyfitSafeText($body['qualifications'] ?? '', 1000);
            $specialties = oxyfitSafeText($body['specialties'] ?? '', 500);
            $bio = oxyfitSafeText($body['bio'] ?? '', 1500);
            $exp = $body['experienceYears'] ?? null;
            $expYears = ($exp !== null && $exp !== '' && is_numeric($exp) && (float)$exp >= 0 && (float)$exp <= 80) ? round((float)$exp, 1) : null;
            $now = date('c');
            $branchId = $tRow['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId);
            try {
                $existing = $db->prepare("SELECT id FROM pt_trainer_profiles WHERE institutionId = ? AND trainerId = ? LIMIT 1");
                $existing->execute([$instId, $tRow['id']]);
                $pid = $existing->fetchColumn();
                if ($pid) {
                    $db->prepare("UPDATE pt_trainer_profiles SET designation = ?, qualifications = ?, specialties = ?, bio = ?, experienceYears = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                        ->execute([$designation, $qualifications, $specialties, $bio, $expYears, (string)($user['id'] ?? ''), $now, $pid]);
                } else {
                    $pid = generateUuid('pttr');
                    $db->prepare("INSERT INTO pt_trainer_profiles (id, institutionId, branchId, trainerId, designation, qualifications, specialties, bio, experienceYears, updatedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$pid, $instId, $branchId, $tRow['id'], $designation, $qualifications, $specialties, $bio, $expYears, (string)($user['id'] ?? ''), $now, $now]);
                }
                if ($designation !== '') {
                    try { $db->prepare("UPDATE users SET designation = ? WHERE id = ?")->execute([$designation, $tRow['id']]); } catch (Throwable $e) {}
                }
            } catch (Throwable $e) {
                jsonError('Trainer profile could not be saved right now.', 500);
            }
            oxyfitPtLogAudit($db, $instId, $branchId, 'trainer_profile', (string)$tRow['id'], 'updated', $user, ['designation' => $designation]);
            jsonResponse(['success' => true, 'profile' => ['trainerId' => (string)$tRow['id'], 'designation' => $designation, 'qualifications' => $qualifications, 'specialties' => $specialties, 'bio' => $bio, 'experienceYears' => $expYears], 'message' => 'Trainer profile saved.']);
        }
    }

    if ($path === '/pt/profiles') {
        if ($method === 'GET') {
            $user = requireAuth();
            $assignmentId = trim((string)($_GET['assignmentId'] ?? ''));
            if ($assignmentId === '') jsonError('Assignment ID is required.', 400);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$assignmentId]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            if (!oxyfitPtCanAccessAssignment($db, $user, $assignment, false)) jsonError('403 Forbidden. Assignment access denied.', 403);
            $pStmt = $db->prepare("SELECT * FROM pt_member_profiles WHERE assignmentId = ? LIMIT 1");
            $pStmt->execute([$assignmentId]);
            $p = $pStmt->fetch(PDO::FETCH_ASSOC) ?: ['goalsJson' => '[]', 'assessmentsJson' => '[]', 'medicalNotes' => '', 'trainerNotes' => ''];
            $isMember = oxyfitPlatformUserRole($user) === 'member';
            $out = [
                'id' => $p['id'] ?? null,
                'assignmentId' => $assignmentId,
                'memberId' => $assignment['memberId'],
                'trainerId' => $assignment['trainerId'],
                'goals' => json_decode((string)($p['goalsJson'] ?? '[]'), true) ?: [],
                'assessments' => json_decode((string)($p['assessmentsJson'] ?? '[]'), true) ?: [],
                'updatedAt' => $p['updatedAt'] ?? null,
            ];
            if (!$isMember) {
                $out['medicalNotes'] = $p['medicalNotes'] ?? '';
                $out['trainerNotes'] = $p['trainerNotes'] ?? '';
            }
            jsonResponse(['success' => true, 'profile' => $out, 'assignment' => oxyfitPtAssignmentDto($assignment)]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            $body = getJsonBody();
            $assignmentId = trim((string)($body['assignmentId'] ?? ''));
            if ($assignmentId === '') jsonError('Assignment ID is required.', 400);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$assignmentId]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            $role = oxyfitPlatformUserRole($user);
            $allowed = isRootUser($user)
                || (oxyfitPtCanAccessAssignment($db, $user, $assignment, true) && ($role !== 'member'))
                || ((string)$assignment['trainerId'] === (string)($user['id'] ?? '') && (in_array($role, ['staff'], true) || hasPermission($user, 'pt', 'edit')));
            if (!$allowed) jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can edit plans and profiles.', 403);
            $goals = [];
            if (isset($body['goals'])) {
                if (is_array($body['goals'])) {
                    foreach ($body['goals'] as $g) {
                        $gv = is_array($g) ? oxyfitSafeText($g['title'] ?? ($g['goal'] ?? json_encode($g)), 300) : oxyfitSafeText($g, 300);
                        if ($gv !== '') $goals[] = $gv;
                    }
                } else {
                    foreach (preg_split('/\r\n|\r|\n/', (string)$body['goals']) as $g) { $g = oxyfitSafeText($g, 300); if ($g !== '') $goals[] = $g; }
                }
            } else $goals = json_decode((string)($body['existingGoals'] ?? '[]'), true) ?: [];
            $assessments = [];
            if (isset($body['assessments']) && is_array($body['assessments'])) {
                foreach ($body['assessments'] as $a) {
                    $clean = oxyfitPlatformCleanArray($a, 0, 3, 600, 30);
                    if (!empty($clean)) $assessments[] = $clean;
                    if (count($assessments) >= 100) break;
                }
            }
            $medical = oxyfitSafeText($body['medicalNotes'] ?? '', 3000);
            $trainerNotes = oxyfitSafeText($body['trainerNotes'] ?? '', 3000);
            $now = date('c');
            $existing = $db->prepare("SELECT id FROM pt_member_profiles WHERE assignmentId = ? LIMIT 1");
            $existing->execute([$assignmentId]);
            $pid = $existing->fetchColumn();
            if ($pid) {
                $db->prepare("UPDATE pt_member_profiles SET goalsJson = ?, assessmentsJson = ?, medicalNotes = ?, trainerNotes = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                    ->execute([json_encode($goals, JSON_UNESCAPED_UNICODE), json_encode($assessments, JSON_UNESCAPED_UNICODE), $medical, $trainerNotes, $user['id'] ?? '', $now, $pid]);
            } else {
                $pid = generateUuid('ptp');
                $db->prepare("INSERT INTO pt_member_profiles (id, institutionId, branchId, assignmentId, memberId, trainerId, goalsJson, assessmentsJson, medicalNotes, trainerNotes, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$pid, $assignment['institutionId'], $assignment['branchId'], $assignmentId, $assignment['memberId'], $assignment['trainerId'], json_encode($goals, JSON_UNESCAPED_UNICODE), json_encode($assessments, JSON_UNESCAPED_UNICODE), $medical, $trainerNotes, $user['id'] ?? '', $now, $now]);
            }
            oxyfitPtLogAudit($db, $assignment['institutionId'], $assignment['branchId'], 'profile', $assignmentId, 'updated', $user, ['goalsCount' => count($goals), 'assessmentsCount' => count($assessments)]);
            oxyfitPtAddHistory($db, $assignment, 'profile_updated', 'Member profile, goals or assessments updated', $user);
            jsonResponse(['success' => true, 'id' => $pid, 'message' => 'Member profile saved.']);
        }
    }

    if ($path === '/pt/workout-plans' || $path === '/pt/diet-plans') {
        $isDiet = $path === '/pt/diet-plans';
        $table = $isDiet ? 'pt_diet_plans' : 'pt_workout_plans';
        $payloadCol = $isDiet ? 'mealsJson' : 'daysJson';
        if ($method === 'GET') {
            $user = requireAuth();
            if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
            $assignmentId = trim((string)($_GET['assignmentId'] ?? ''));
            $where = [];
            $params = [];
            if ($assignmentId !== '') {
                $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
                $aStmt->execute([$assignmentId]);
                $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
                if (!$assignment) jsonError('Assignment not found.', 404);
                if (!oxyfitPtCanAccessAssignment($db, $user, $assignment, false)) jsonError('403 Forbidden. Assignment access denied.', 403);
                $where[] = 'assignmentId = ?';
                $params[] = $assignmentId;
            } else {
                $role = oxyfitPlatformUserRole($user);
                if ($role === 'member') {
                    $ids = oxyfitPtMemberIdentifiers($db, $user);
                    if (empty($ids)) $where[] = '1=0';
                    else { $in = implode(',', array_fill(0, count($ids), '?')); $where[] = "memberId IN ($in)"; foreach ($ids as $x) $params[] = $x; }
                } elseif ($role === 'staff') {
                    $where[] = 'trainerId = ?';
                    $params[] = (string)$user['id'];
                } else {
                    if (!isRootUser($user)) { $where[] = 'institutionId = ?'; $params[] = (string)($user['institutionId'] ?? 'inst_default'); }
                    if (!oxyfitPlatformIsTenantWide($user)) {
                        $allowed = getScopedBranchIds($user, $db);
                        if ($allowed !== null) {
                            if (empty($allowed)) $where[] = '1=0';
                            else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                        }
                    }
                }
            }
            $stmt = $db->prepare("SELECT * FROM {$table}" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY createdAt DESC LIMIT 500");
            $stmt->execute($params);
            $plans = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $plans[] = [
                    'id' => $r['id'], 'institutionId' => $r['institutionId'], 'branchId' => $r['branchId'],
                    'assignmentId' => $r['assignmentId'], 'memberId' => $r['memberId'], 'trainerId' => $r['trainerId'],
                    'title' => $r['title'], 'goal' => $r['goal'] ?? '', 'startDate' => $r['startDate'] ?? '', 'endDate' => $r['endDate'] ?? '',
                    $isDiet ? 'meals' : 'days' => json_decode((string)($r[$payloadCol] ?? '[]'), true) ?: [],
                    'status' => $r['status'] ?? 'active', 'notes' => $r['notes'] ?? '',
                    'createdBy' => $r['createdBy'] ?? '', 'createdAt' => $r['createdAt'] ?? '', 'updatedAt' => $r['updatedAt'] ?? '',
                ];
            }
            jsonResponse(['success' => true, 'plans' => $plans]);
        }

        if ($method === 'POST') {
            $user = requireAuth();
            $body = getJsonBody();
            $assignmentId = trim((string)($body['assignmentId'] ?? ''));
            if ($assignmentId === '') jsonError('Assignment is required.', 400);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$assignmentId]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            $allowed = oxyfitPtCanManage($user) || ((string)$assignment['trainerId'] === (string)($user['id'] ?? '') && (oxyfitPlatformUserRole($user) === 'staff' || hasPermission($user, 'pt', 'edit')));
            if (!$allowed) jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can create plans.', 403);
            if (!oxyfitPtCanAccessAssignment($db, $user, $assignment, true)) jsonError('403 Forbidden. Assignment access denied.', 403);
            $title = oxyfitSafeText($body['title'] ?? '', 180);
            if ($title === '') jsonError('Plan title is required.', 400);
            $goal = oxyfitSafeText($body['goal'] ?? '', 180);
            $startDate = trim((string)($body['startDate'] ?? ''));
            $endDate = trim((string)($body['endDate'] ?? ''));
            if ($startDate !== '' && !oxyfitPtValidDate($startDate)) jsonError('Start date must be YYYY-MM-DD.', 400);
            if ($endDate !== '' && (!oxyfitPtValidDate($endDate) || ($startDate !== '' && $endDate < $startDate))) jsonError('End date is invalid.', 400);
            $payloadKey = $isDiet ? 'meals' : 'days';
            $payload = oxyfitPlatformCleanArray(is_array($body[$payloadKey] ?? null) ? $body[$payloadKey] : [], 0, 4, 2000, 100);
            $status = in_array(($body['status'] ?? 'active'), ['active', 'archived'], true) ? ($body['status'] ?? 'active') : 'active';
            $notes = oxyfitSafeText($body['notes'] ?? '', 2000);
            $id = generateUuid($isDiet ? 'ptdiet' : 'ptwork');
            $now = date('c');
            $db->prepare("INSERT INTO {$table} (id, institutionId, branchId, assignmentId, memberId, trainerId, title, goal, startDate, endDate, {$payloadCol}, status, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $assignment['institutionId'], $assignment['branchId'], $assignmentId, $assignment['memberId'], $assignment['trainerId'], $title, $goal, $startDate !== '' ? $startDate : null, $endDate !== '' ? $endDate : null, json_encode($payload, JSON_UNESCAPED_UNICODE), $status, $notes, $user['id'] ?? '', $now, $now]);
            oxyfitPtLogAudit($db, $assignment['institutionId'], $assignment['branchId'], $isDiet ? 'diet_plan' : 'workout_plan', $id, 'created', $user, ['assignmentId' => $assignmentId, 'title' => $title]);
            oxyfitPtAddHistory($db, $assignment, $isDiet ? 'diet_plan_created' : 'workout_plan_created', ($isDiet ? 'Diet' : 'Workout') . " plan created: {$title}", $user);
            if ((string)$assignment['trainerId'] === (string)($user['id'] ?? '')) {
                $m = $db->prepare("SELECT email, name FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
                $m->execute([$assignment['institutionId'], $assignment['memberId'], $assignment['memberId']]);
                $mem = $m->fetch(PDO::FETCH_ASSOC);
                oxyfitPlatformNotify($db, $assignment['institutionId'], $assignment['branchId'], (string)($mem['email'] ?? ''), (string)($mem['name'] ?? ''), ($isDiet ? 'Diet plan' : 'Workout plan') . ' assigned: ' . $title, '<p>Your trainer added a new ' . ($isDiet ? 'diet plan' : 'workout plan') . ': ' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '.</p>', 'pt_plan', ['planId' => $id]);
            }
            jsonResponse(['success' => true, 'id' => $id, 'message' => 'Plan created.']);
        }

        if ($method === 'PUT') {
            $user = requireAuth();
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('Plan ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Plan not found.', 404);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$row['assignmentId']]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            $allowed = oxyfitPtCanManage($user) || ((string)$assignment['trainerId'] === (string)($user['id'] ?? '') && (oxyfitPlatformUserRole($user) === 'staff' || hasPermission($user, 'pt', 'edit')));
            if (!$allowed || !oxyfitPtCanAccessAssignment($db, $user, $assignment, true)) jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can modify plans.', 403);
            $title = array_key_exists('title', $body) ? oxyfitSafeText($body['title'], 180) : $row['title'];
            if ($title === '') jsonError('Plan title is required.', 400);
            $payloadKey = $isDiet ? 'meals' : 'days';
            $payload = array_key_exists($payloadKey, $body) && is_array($body[$payloadKey]) ? oxyfitPlatformCleanArray($body[$payloadKey], 0, 4, 2000, 100) : (json_decode((string)$row[$payloadCol], true) ?: []);
            $status = array_key_exists('status', $body) && in_array($body['status'], ['active', 'archived'], true) ? $body['status'] : ($row['status'] ?? 'active');
            $goal = array_key_exists('goal', $body) ? oxyfitSafeText($body['goal'], 180) : ($row['goal'] ?? '');
            $startDate = array_key_exists('startDate', $body) ? trim((string)$body['startDate']) : (string)($row['startDate'] ?? '');
            $endDate = array_key_exists('endDate', $body) ? trim((string)$body['endDate']) : (string)($row['endDate'] ?? '');
            if ($startDate !== '' && !oxyfitPtValidDate($startDate)) jsonError('Start date must be YYYY-MM-DD.', 400);
            if ($endDate !== '' && !oxyfitPtValidDate($endDate)) jsonError('End date must be YYYY-MM-DD.', 400);
            $notes = array_key_exists('notes', $body) ? oxyfitSafeText($body['notes'], 2000) : ($row['notes'] ?? '');
            $db->prepare("UPDATE {$table} SET title = ?, goal = ?, startDate = ?, endDate = ?, {$payloadCol} = ?, status = ?, notes = ?, updatedAt = ? WHERE id = ?")
                ->execute([$title, $goal, $startDate !== '' ? $startDate : null, $endDate !== '' ? $endDate : null, json_encode($payload, JSON_UNESCAPED_UNICODE), $status, $notes, date('c'), $row['id']]);
            oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], $isDiet ? 'diet_plan' : 'workout_plan', $row['id'], 'updated', $user, ['title' => $title, 'status' => $status]);
            oxyfitPtAddHistory($db, $assignment, $isDiet ? 'diet_plan_updated' : 'workout_plan_updated', ($isDiet ? 'Diet' : 'Workout') . " plan updated: {$title} ({$status})", $user);
            jsonResponse(['success' => true, 'message' => 'Plan updated.']);
        }

        if ($method === 'DELETE') {
            $user = requireAuth();
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('Plan ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Plan not found.', 404);
            $isAssignedTrainer = (string)$row['trainerId'] === (string)($user['id'] ?? '') && (oxyfitPlatformUserRole($user) === 'staff' || hasPermission($user, 'pt', 'edit'));
            if (!isRootUser($user) && !$isAssignedTrainer && !oxyfitPtCanManage($user)) jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can delete plans.', 403);
            if (!isRootUser($user) && !oxyfitPlatformCanAccessBranch($user, (string)$row['institutionId'], $row['branchId'])) jsonError('403 Forbidden. Branch access denied.', 403);
            $db->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$row['id']]);
            oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], $isDiet ? 'diet_plan' : 'workout_plan', $row['id'], 'deleted', $user, ['title' => $row['title']]);
            jsonResponse(['success' => true, 'message' => 'Plan removed.']);
        }
    }

    if ($path === '/pt/sessions') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
            $assignmentId = trim((string)($_GET['assignmentId'] ?? ''));
            $where = [];
            $params = [];
            $role = oxyfitPlatformUserRole($user);
            if ($assignmentId !== '') {
                $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
                $aStmt->execute([$assignmentId]);
                $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
                if (!$assignment) jsonError('Assignment not found.', 404);
                if (!oxyfitPtCanAccessAssignment($db, $user, $assignment, false)) jsonError('403 Forbidden. Assignment access denied.', 403);
                $where[] = 'assignmentId = ?';
                $params[] = $assignmentId;
            } elseif ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if (empty($ids)) $where[] = '1=0';
                else { $in = implode(',', array_fill(0, count($ids), '?')); $where[] = "memberId IN ($in)"; foreach ($ids as $x) $params[] = $x; }
            } elseif ($role === 'staff') {
                $where[] = 'trainerId = ?';
                $params[] = (string)$user['id'];
            } else {
                if (!isRootUser($user)) { $where[] = 'institutionId = ?'; $params[] = (string)($user['institutionId'] ?? 'inst_default'); }
                if (!oxyfitPlatformIsTenantWide($user)) {
                    $allowed = getScopedBranchIds($user, $db);
                    if ($allowed !== null) {
                        if (empty($allowed)) $where[] = '1=0';
                        else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                    }
                }
            }
            if (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['from'])) { $where[] = 'sessionDate >= ?'; $params[] = (string)$_GET['from']; }
            if (!empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['to'])) { $where[] = 'sessionDate <= ?'; $params[] = (string)$_GET['to']; }
            $stmt = $db->prepare("SELECT * FROM pt_sessions" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY sessionDate DESC, startTime DESC LIMIT 500");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'sessions' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            $body = getJsonBody();
            $assignmentId = trim((string)($body['assignmentId'] ?? ''));
            if ($assignmentId === '') jsonError('Assignment is required.', 400);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$assignmentId]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            $allowed = oxyfitPtCanManage($user) || ((string)$assignment['trainerId'] === (string)($user['id'] ?? '') && (oxyfitPlatformUserRole($user) === 'staff' || hasPermission($user, 'pt', 'edit')));
            if (!$allowed || !oxyfitPtCanAccessAssignment($db, $user, $assignment, true)) jsonError('403 Forbidden. Only the assigned trainer or authorised managers can schedule sessions.', 403);
            $date = trim((string)($body['sessionDate'] ?? ($body['date'] ?? '')));
            if (!oxyfitPtValidDate($date)) jsonError('Session date must be YYYY-MM-DD.', 400);
            $start = trim((string)($body['startTime'] ?? ''));
            $end = trim((string)($body['endTime'] ?? ''));
            if ($start !== '' && !oxyfitPtTimeValid($start)) jsonError('Start time must be HH:MM.', 400);
            if ($end !== '' && !oxyfitPtTimeValid($end)) jsonError('End time must be HH:MM.', 400);
            if ($start !== '' && $end !== '' && $end <= $start) jsonError('End time must be after start time.', 400);
            $status = strtolower(trim((string)($body['status'] ?? 'scheduled')));
            if (!in_array($status, ['scheduled', 'completed', 'cancelled', 'no_show'], true)) $status = 'scheduled';
            $notes = oxyfitSafeText($body['notes'] ?? '', 2000);
            $id = generateUuid('ptsess');
            $now = date('c');
            $instIdSession = (string)$assignment['institutionId'];
            $settings = oxyfitPtWorkflowSettings($db, $instIdSession);
            $deadline = date('c', time() + max(1, (int)$settings['confirmationDeadlineHours']) * 3600);
            // A session recorded as already done still needs the member to acknowledge completion.
            $confirmationStatus = $status === 'completed' ? 'awaiting_completion_confirmation' : ($status === 'cancelled' ? 'cancelled' : 'awaiting_client_confirmation');
            $db->prepare("INSERT INTO pt_sessions (id, institutionId, branchId, assignmentId, memberId, trainerId, sessionDate, startTime, endTime, status, notes, createdBy, createdAt, updatedAt, confirmationStatus, clientNotifiedAt, confirmationDeadline, reminderCount, releaseStatus) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)")
                ->execute([$id, $instIdSession, $assignment['branchId'], $assignmentId, $assignment['memberId'], $assignment['trainerId'], $date, $start !== '' ? $start : null, $end !== '' ? $end : null, $status, $notes, $user['id'] ?? '', $now, $now, $confirmationStatus, $now, $deadline, $confirmationStatus === 'cancelled' ? 'released' : 'held']);
            oxyfitPtLogAudit($db, $instIdSession, $assignment['branchId'], 'session', $id, 'created', $user, ['assignmentId' => $assignmentId, 'date' => $date, 'confirmationStatus' => $confirmationStatus]);
            oxyfitPtAddHistory($db, $assignment, 'session_scheduled', "Session scheduled for {$date}" . ($start !== '' ? " at {$start}" : ''), $user);
            try {
                $sessionState = oxyfitPtSessionState($db, $id, $instIdSession);
                if ($sessionState) {
                    oxyfitPtSessionEvent($db, $sessionState, 'scheduled', 'scheduled', $confirmationStatus, $user, "Session scheduled for {$date} {$start}; awaiting client confirmation.", ['confirmationDeadline' => $deadline]);
                    if ($confirmationStatus === 'awaiting_client_confirmation') {
                        oxyfitPtNotifyClient($db, $sessionState, 'Confirm your OxyFit PT session', "Your personal training session is scheduled for {$date} {$start}. Please confirm or raise a dispute from your member portal before {$deadline}.");
                    }
                }
            } catch (Throwable $e) {}
            $m = $db->prepare("SELECT email, name FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
            $m->execute([$instIdSession, $assignment['memberId'], $assignment['memberId']]);
            $mem = $m->fetch(PDO::FETCH_ASSOC);
            oxyfitPlatformNotify($db, $instIdSession, $assignment['branchId'], (string)($mem['email'] ?? ''), (string)($mem['name'] ?? ''), 'Personal Training session scheduled', '<p>Your PT session is scheduled for ' . htmlspecialchars($date . ' ' . $start, ENT_QUOTES, 'UTF-8') . '. Please confirm the session from your member portal.</p>', 'pt_session', ['sessionId' => $id]);
            jsonResponse(['success' => true, 'id' => $id, 'confirmationStatus' => $confirmationStatus, 'message' => 'Session scheduled. Client confirmation requested.']);
        }
        if ($method === 'PUT') {
            $user = requireAuth();
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('Session ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM pt_sessions WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('Session not found.', 404);
            $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
            $aStmt->execute([$row['assignmentId']]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) jsonError('Assignment not found.', 404);
            $role = oxyfitPlatformUserRole($user);
            $isMember = $role === 'member';
            if ($isMember) {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if (!in_array((string)$row['memberId'], $ids, true)) jsonError('403 Forbidden. You can only update feedback for your own sessions.', 403);
                if (!array_key_exists('memberFeedback', $body)) jsonError('403 Forbidden. Members can only submit session feedback.', 403);
                $feedback = oxyfitSafeText($body['memberFeedback'], 2000);
                $db->prepare("UPDATE pt_sessions SET memberFeedback = ?, updatedAt = ? WHERE id = ?")->execute([$feedback, date('c'), $row['id']]);
                oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], 'session', $row['id'], 'member_feedback', $user, []);
                oxyfitPtAddHistory($db, $assignment, 'session_feedback', "Member feedback submitted for session on {$row['sessionDate']}", $user);
                jsonResponse(['success' => true, 'message' => 'Feedback saved.']);
            }
            $allowed = oxyfitPtCanManage($user) || ((string)$assignment['trainerId'] === (string)($user['id'] ?? '') && ($role === 'staff' || hasPermission($user, 'pt', 'edit')));
            if (!$allowed || !oxyfitPtCanAccessAssignment($db, $user, $assignment, true)) jsonError('403 Forbidden. Only the assigned trainer or authorised managers can update sessions.', 403);
            $status = array_key_exists('status', $body) ? strtolower(trim((string)$body['status'])) : (string)$row['status'];
            if (!in_array($status, ['scheduled', 'completed', 'cancelled', 'no_show', 'missed'], true)) $status = (string)$row['status'];
            $attendance = array_key_exists('attendanceStatus', $body) ? strtolower(trim((string)$body['attendanceStatus'])) : (string)($row['attendanceStatus'] ?? '');
            if ($attendance !== '' && !in_array($attendance, ['present', 'absent', 'late', 'excused', 'scheduled'], true)) jsonError('Invalid attendance status.', 400);
            $date = array_key_exists('sessionDate', $body) ? trim((string)$body['sessionDate']) : (string)$row['sessionDate'];
            if (!oxyfitPtValidDate($date)) jsonError('Session date must be YYYY-MM-DD.', 400);
            $start = array_key_exists('startTime', $body) ? trim((string)$body['startTime']) : (string)($row['startTime'] ?? '');
            $end = array_key_exists('endTime', $body) ? trim((string)$body['endTime']) : (string)($row['endTime'] ?? '');
            if ($start !== '' && !oxyfitPtTimeValid($start)) jsonError('Start time must be HH:MM.', 400);
            if ($end !== '' && !oxyfitPtTimeValid($end)) jsonError('End time must be HH:MM.', 400);
            $notes = array_key_exists('notes', $body) ? oxyfitSafeText($body['notes'], 2000) : (string)($row['notes'] ?? '');
            $trainerFeedback = array_key_exists('trainerFeedback', $body) ? oxyfitSafeText($body['trainerFeedback'], 2000) : (string)($row['trainerFeedback'] ?? '');
            $state = (string)($row['confirmationStatus'] ?? '');
            $newState = $state;
            if ($status !== (string)$row['status']) {
                if (in_array($state, OXYFIT_PT_TERMINAL_STATES, true)) jsonError("This session is already closed ({$state}); its status cannot be changed here.", 409);
                // Completion still needs the member's acknowledgement; only the workflow can mark a session completed.
                $newState = ['completed' => 'awaiting_completion_confirmation', 'cancelled' => 'cancelled', 'no_show' => 'client_absent', 'missed' => 'client_absent', 'scheduled' => ($state !== '' ? $state : 'awaiting_client_confirmation')][$status] ?? $state;
            }
            $db->prepare("UPDATE pt_sessions SET sessionDate = ?, startTime = ?, endTime = ?, status = ?, attendanceStatus = ?, notes = ?, trainerFeedback = ?, confirmationStatus = ?, releaseStatus = ?, updatedAt = ? WHERE id = ?")
                ->execute([$date, $start !== '' ? $start : null, $end !== '' ? $end : null, $status, $attendance !== '' ? $attendance : null, $notes, $trainerFeedback, $newState !== '' ? $newState : null, in_array($newState, OXYFIT_PT_TERMINAL_STATES, true) ? 'released' : (string)($row['releaseStatus'] ?? 'held'), date('c'), $row['id']]);
            if ($newState !== $state) {
                $sessionState = oxyfitPtSessionState($db, $row['id'], (string)$row['institutionId']);
                if ($sessionState) {
                    oxyfitPtSessionEvent($db, $sessionState, 'legacy_status_update', $state, $newState, $user, "Status set to {$status}", ['legacyStatus' => $status]);
                    if ($newState === 'awaiting_completion_confirmation') oxyfitPtNotifyClient($db, $sessionState, 'Please confirm your PT session completion', 'Your trainer recorded the session as completed. Please confirm completion or raise a dispute.');
                }
            }
            oxyfitPtLogAudit($db, $row['institutionId'], $row['branchId'], 'session', $row['id'], 'updated', $user, ['status' => $status, 'attendanceStatus' => $attendance]);
            oxyfitPtAddHistory($db, $assignment, 'session_updated', "Session on {$date} updated ({$status}" . ($attendance !== '' ? ", {$attendance}" : '') . ')', $user);
            jsonResponse(['success' => true, 'message' => 'Session updated.']);
        }
    }

    if ($path === '/pt/audit' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitPtCanView($user)) jsonError('403 Forbidden. Personal Training access denied.', 403);
        $role = oxyfitPlatformUserRole($user);
        $entityType = trim((string)($_GET['entityType'] ?? ''));
        $entityId = trim((string)($_GET['entityId'] ?? ''));
        $where = [];
        $params = [];
        if (!isRootUser($user)) { $where[] = 'institutionId = ?'; $params[] = (string)($user['institutionId'] ?? 'inst_default'); }
        if ($entityType !== '') { $where[] = 'entityType = ?'; $params[] = $entityType; }
        if ($entityId !== '') { $where[] = 'entityId = ?'; $params[] = $entityId; }
        if ($role === 'member' && $entityId === '') {
            $where[] = '1=0';
        }
        if ($role === 'staff' && $entityId === '') {
            $where[] = 'actorId = ?';
            $params[] = (string)$user['id'];
        }
        if (!$entityId) { $where[] = "actorRole != ''"; }
        // Instructors may only inspect audit entries for their own assignments,
        // plans, sessions, profiles, availability and trainer profile.
        if ($role === 'staff' && $entityId !== '') {
            $owns = false;
            if ($entityType === 'assignment' || $entityType === 'profile') {
                $ownStmt = $db->prepare("SELECT COUNT(*) FROM pt_assignments WHERE id = ? AND institutionId = ? AND trainerId = ?");
                $ownStmt->execute([$entityId, (string)($user['institutionId'] ?? 'inst_default'), (string)$user['id']]);
                $owns = (int)$ownStmt->fetchColumn() > 0;
            } elseif ($entityType === 'session') {
                $ownStmt = $db->prepare("SELECT COUNT(*) FROM pt_sessions WHERE id = ? AND institutionId = ? AND trainerId = ?");
                $ownStmt->execute([$entityId, (string)($user['institutionId'] ?? 'inst_default'), (string)$user['id']]);
                $owns = (int)$ownStmt->fetchColumn() > 0;
            } elseif ($entityType === 'workout_plan' || $entityType === 'diet_plan') {
                $tableName = $entityType === 'diet_plan' ? 'pt_diet_plans' : 'pt_workout_plans';
                $ownStmt = $db->prepare("SELECT COUNT(*) FROM {$tableName} WHERE id = ? AND institutionId = ? AND trainerId = ?");
                $ownStmt->execute([$entityId, (string)($user['institutionId'] ?? 'inst_default'), (string)$user['id']]);
                $owns = (int)$ownStmt->fetchColumn() > 0;
            } elseif ($entityType === 'availability') {
                $ownStmt = $db->prepare("SELECT COUNT(*) FROM pt_trainer_availability WHERE id = ? AND institutionId = ? AND trainerId = ?");
                $ownStmt->execute([$entityId, (string)($user['institutionId'] ?? 'inst_default'), (string)$user['id']]);
                $owns = (int)$ownStmt->fetchColumn() > 0;
            } elseif ($entityType === 'trainer_profile') {
                $owns = $entityId === (string)$user['id'];
            }
            if (!$owns) jsonError('403 Forbidden. Audit history access denied.', 403);
        }
        $stmt = $db->prepare("SELECT * FROM pt_audit_log" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY createdAt DESC, id DESC LIMIT 300");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Members only see audit entries directly tied to their own assignments,
        // plans, profiles or sessions. Never infer access from an unrelated record.
        if ($role === 'member' && $entityId !== '') {
            $ids = oxyfitPtMemberIdentifiers($db, $user);
            $visible = false;
            if (!empty($ids)) {
                if ($entityType === 'assignment') {
                    $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
                    $aStmt->execute([$entityId]);
                    $a = $aStmt->fetch(PDO::FETCH_ASSOC);
                    $visible = $a && oxyfitPtCanAccessAssignment($db, $user, $a, false);
                } elseif ($entityType === 'profile') {
                    $aStmt = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? LIMIT 1");
                    $aStmt->execute([$entityId]);
                    $a = $aStmt->fetch(PDO::FETCH_ASSOC);
                    $visible = $a && oxyfitPtCanAccessAssignment($db, $user, $a, false);
                } elseif ($entityType === 'session') {
                    $sStmt = $db->prepare("SELECT memberId FROM pt_sessions WHERE id = ? LIMIT 1");
                    $sStmt->execute([$entityId]);
                    $mid = (string)$sStmt->fetchColumn();
                    $visible = $mid !== '' && in_array($mid, $ids, true);
                } elseif ($entityType === 'workout_plan' || $entityType === 'diet_plan') {
                    $table = $entityType === 'diet_plan' ? 'pt_diet_plans' : 'pt_workout_plans';
                    $pStmt = $db->prepare("SELECT memberId FROM {$table} WHERE id = ? LIMIT 1");
                    $pStmt->execute([$entityId]);
                    $mid = (string)$pStmt->fetchColumn();
                    $visible = $mid !== '' && in_array($mid, $ids, true);
                }
            }
            if (!$visible) jsonError('403 Forbidden. Audit history access denied.', 403);
        }
        jsonResponse(['success' => true, 'audit' => $rows]);
    }
}

// ---------------------------------------------------------------------------
// Lifetime BMI & Body Composition Analytics
// ---------------------------------------------------------------------------
function oxyfitBmiRound(?float $v, int $decimals = 2): ?float {
    return $v === null ? null : round($v, $decimals);
}

function oxyfitBmiTenantSettings(PDO $db, string $instId): array {
    $defaults = [
        'allowMemberRecord' => true,
        'allowMemberEdit' => false,
        'showTrainerComments' => true,
        'showBloodPressureToMembers' => false,
        'requireStaffApproval' => false,
    ];
    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'bmiTenantSettings' LIMIT 1");
        $stmt->execute();
        $all = json_decode((string)$stmt->fetchColumn(), true);
        if (is_array($all) && isset($all[$instId]) && is_array($all[$instId])) {
            return array_merge($defaults, $all[$instId]);
        }
    } catch (Throwable $e) {}
    return $defaults;
}

function oxyfitBmiSaveTenantSettings(PDO $db, string $instId, array $settings): array {
    $current = oxyfitBmiTenantSettings($db, $instId);
    $merged = array_merge($current, $settings);
    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'bmiTenantSettings' LIMIT 1");
        $stmt->execute();
        $all = json_decode((string)$stmt->fetchColumn(), true);
        if (!is_array($all)) $all = [];
        $all[$instId] = $merged + ['updatedAt' => date('c')];
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? "REPLACE INTO config (`key`, `value`) VALUES ('bmiTenantSettings', ?)"
            : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('bmiTenantSettings', ?)";
        $db->prepare($sql)->execute([json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    } catch (Throwable $e) {}
    return $merged;
}

/**
 * Convert submitted height/weight/waist/hip/mass to canonical metric storage (cm, kg)
 * while preserving the original units and raw values. Optional metrics return null
 * when not supplied; values are never guessed or invented.
 */
function oxyfitBmiNormalizeMeasurements(array $body, array &$errors): array {
    $heightUnit = strtolower(trim((string)($body['heightUnit'] ?? 'cm')));
    if (!in_array($heightUnit, ['cm', 'in', 'ft_in', 'm', 'ft'], true)) {
        $errors[] = 'Height unit must be cm, m, in or ft.';
        $heightUnit = 'cm';
    }
    $weightUnit = strtolower(trim((string)($body['weightUnit'] ?? 'kg')));
    if (!in_array($weightUnit, ['kg', 'lb'], true)) {
        $errors[] = 'Weight unit must be kg or lb.';
        $weightUnit = 'kg';
    }
    $rawHeight = $body['height'] ?? ($body['heightCm'] ?? null);
    $rawWeight = $body['weight'] ?? ($body['weightKg'] ?? null);
    if ($heightUnit === 'cm' && isset($body['heightCm']) && $body['heightCm'] !== '') $rawHeight = $body['heightCm'];
    if ($weightUnit === 'kg' && isset($body['weightKg']) && $body['weightKg'] !== '') $rawWeight = $body['weightKg'];
    if ($heightUnit === 'ft_in' && (isset($body['heightFt']) || isset($body['heightIn']))) {
        $ft = is_numeric($body['heightFt'] ?? 0) ? (float)($body['heightFt'] ?? 0) : 0;
        $inch = is_numeric($body['heightIn'] ?? 0) ? (float)($body['heightIn'] ?? 0) : 0;
        $rawHeight = $ft * 12 + $inch;
    }
    $heightCm = null;
    if ($rawHeight !== null && $rawHeight !== '') {
        if (!is_numeric($rawHeight)) { $errors[] = 'Height must be a number.'; }
        else {
            $rh = (float)$rawHeight;
            if ($rh <= 0 || $rh > 1000) $errors[] = 'Height must be greater than zero and within a realistic range.';
            $heightCm = $heightUnit === 'cm' ? $rh : ($heightUnit === 'm' ? $rh * 100 : $rh * 2.54);
            $heightCm = oxyfitBmiRound($heightCm, 2);
            if ($heightCm !== null && ($heightCm < 30 || $heightCm > 300)) $errors[] = 'Height must be between 30 cm and 300 cm (about 1 ft to 9 ft 10 in).';
        }
    }
    $weightKg = null;
    if ($rawWeight !== null && $rawWeight !== '') {
        if (!is_numeric($rawWeight)) { $errors[] = 'Weight must be a number.'; }
        else {
            $rw = (float)$rawWeight;
            if ($rw <= 0 || $rw > 1500) $errors[] = 'Weight must be greater than zero and within a realistic range.';
            $weightKg = $weightUnit === 'kg' ? $rw : $rw * 0.45359237;
            $weightKg = oxyfitBmiRound($weightKg, 2);
            if ($weightKg !== null && ($weightKg < 2 || $weightKg > 650)) $errors[] = 'Weight must be between 2 kg and 650 kg.';
        }
    }
    return [
        'heightUnit' => $heightUnit === 'ft_in' || $heightUnit === 'ft' ? 'in' : $heightUnit,
        'weightUnit' => $weightUnit,
        'rawHeight' => ($rawHeight !== null && $rawHeight !== '' && is_numeric($rawHeight)) ? oxyfitBmiRound((float)$rawHeight, 2) : null,
        'rawWeight' => ($rawWeight !== null && $rawWeight !== '' && is_numeric($rawWeight)) ? oxyfitBmiRound((float)$rawWeight, 2) : null,
        'heightCm' => $heightCm,
        'weightKg' => $weightKg,
    ];
}

function oxyfitBmiCompute(?float $weightKg, ?float $heightCm): ?float {
    if ($weightKg === null || $heightCm === null) return null;
    $m = $heightCm / 100;
    if ($m <= 0) return null;
    return round($weightKg / ($m * $m), 2);
}

function oxyfitBmiComputeWhr(?float $waistCm, ?float $hipCm): ?float {
    if ($waistCm === null || $hipCm === null || $hipCm <= 0) return null;
    return round($waistCm / $hipCm, 2);
}

function oxyfitBmiAgeOnDate(?string $dob, string $date): ?int {
    if (!$dob || !preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($dob, 0, 10))) return null;
    try {
        $d = new DateTime(substr($dob, 0, 10));
        $ref = new DateTime($date);
        if ($d > $ref) return null;
        return (int)$d->diff($ref)->y;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Recognised screening categories with age-appropriate handling.
 * Children/adolescents use BMI-for-age percentile bands conceptually (not a single adult cut-off);
 * without a growth reference we avoid adult classification and explicitly flag screening-only.
 */
function oxyfitBmiClassify(?float $bmi, ?int $age): array {
    $caveat = 'BMI is a screening indicator only and is not a medical diagnosis. Consult a qualified health professional for interpretation.';
    if ($bmi === null) {
        return [
            'category' => 'Not calculated',
            'key' => 'unavailable',
            'label' => 'Insufficient measurements',
            'explanation' => 'Height and weight were not both available for this entry, so BMI could not be calculated.',
            'caveat' => $caveat,
            'isAdultScale' => false,
            'ageGroup' => $age !== null ? ($age < 5 ? 'under_5' : ($age < 18 ? 'child_adolescent' : ($age >= 65 ? 'older_adult' : 'adult'))) : 'unknown',
        ];
    }
    if ($age !== null && $age < 18) {
        return [
            'category' => 'Needs age-specific assessment',
            'key' => 'paediatric_review',
            'label' => 'Requires BMI-for-age percentile review',
            'explanation' => 'For children and adolescents, BMI should be interpreted using age- and sex-specific growth percentiles rather than adult thresholds. Ask your trainer or clinician to review this value.',
            'caveat' => $caveat,
            'isAdultScale' => false,
            'ageGroup' => $age < 5 ? 'under_5' : 'child_adolescent',
        ];
    }
    $cat = 'Normal weight';
    $key = 'normal';
    $label = 'Healthy range';
    $explain = 'BMI falls within the commonly cited healthy adult range.';
    if ($bmi < 16) { $cat = 'Severe thinness'; $key = 'severe_thin'; $label = 'Severe thinness range'; $explain = 'BMI is below 16, well below the healthy adult range.'; }
    elseif ($bmi < 18.5) { $cat = 'Underweight'; $key = 'underweight'; $label = 'Underweight range'; $explain = 'BMI is below 18.5, below the healthy adult range.'; }
    elseif ($bmi >= 40) { $cat = 'Obesity class III'; $key = 'obese_3'; $label = 'Obesity class III range'; $explain = 'BMI is 40 or above, in the obesity class III range.'; }
    elseif ($bmi >= 35) { $cat = 'Obesity class II'; $key = 'obese_2'; $label = 'Obesity class II range'; $explain = 'BMI is between 35 and 39.9, in the obesity class II range.'; }
    elseif ($bmi >= 30) { $cat = 'Obesity class I'; $key = 'obese_1'; $label = 'Obesity class I range'; $explain = 'BMI is between 30 and 34.9, in the obesity class I range.'; }
    elseif ($bmi >= 25) { $cat = 'Overweight'; $key = 'overweight'; $label = 'Overweight range'; $explain = 'BMI is between 25 and 29.9, above the healthy adult range.'; }
    return [
        'category' => $cat,
        'key' => $key,
        'label' => $label,
        'explanation' => $explain,
        'caveat' => $caveat,
        'isAdultScale' => true,
        'ageGroup' => $age !== null && $age >= 65 ? 'older_adult' : 'adult',
    ];
}

function oxyfitBmiSafeguards(): array {
    return [
        'screeningOnly' => true,
        'statement' => 'BMI and body-composition values are screening and tracking indicators, not a medical diagnosis or treatment recommendation.',
        'ageGuidance' => 'Children and adolescents (under 18) require age- and sex-specific BMI-for-age percentile references; adult thresholds are not applied automatically.',
        'limitations' => [
            'BMI does not distinguish muscle from fat and may misinterpret very muscular or frail body types.',
            'Body-composition devices differ in accuracy; compare trends from the same device/method over time.',
            'Waist-to-hip ratio and waist circumference are additional screening indicators and should be interpreted with clinical context.',
            'Measurement precision, hydration, time of day and clothing can affect results.',
        ],
        'references' => [
            'World Health Organization — BMI classification for adults',
            'CDC — BMI-for-age percentile growth charts for children and adolescents',
            'Consult a qualified clinician for diagnosis or medical advice.',
        ],
    ];
}

function oxyfitBmiPreferences(PDO $db, string $instId, string $userId): array {
    $stmt = $db->prepare("SELECT * FROM member_bmi_preferences WHERE institutionId = ? AND userId = ? LIMIT 1");
    $stmt->execute([$instId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'unitSystem' => $row['unitSystem'] ?? 'metric',
        'locale' => $row['locale'] ?? 'en-IN',
        'dateFormat' => $row['dateFormat'] ?? 'YYYY-MM-DD',
    ];
}

function oxyfitBmiCanManage(array $user): bool {
    $role = oxyfitPlatformUserRole($user);
    if (in_array($role, ['root', 'admin', 'global_manager', 'branch_manager', 'staff'], true)) return true;
    return hasPermission($user, 'bmi', 'edit') || hasPermission($user, 'bmi', 'manage');
}

function oxyfitBmiLoadMember(PDO $db, string $instId, string $memberId): ?array {
    $stmt = $db->prepare("SELECT id, institutionId, studentId, name, email, phone, branchId, dob, gender FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
    $stmt->execute([$instId, $memberId, $memberId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function oxyfitBmiInstructorAssigned(PDO $db, string $instId, string $memberId, string $trainerId): bool {
    $member = oxyfitBmiLoadMember($db, $instId, $memberId);
    if (!$member) return false;
    $aStmt = $db->prepare("SELECT id FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND trainerId = ? AND status IN ('active','paused') LIMIT 1");
    $aStmt->execute([$instId, $member['studentId'] ?: $member['id'], $trainerId]);
    if ($aStmt->fetchColumn()) return true;
    $aStmt2 = $db->prepare("SELECT id FROM pt_assignments WHERE institutionId = ? AND (memberId = ? OR memberId = ?) AND trainerId = ? AND status IN ('active','paused') LIMIT 1");
    $aStmt2->execute([$instId, $member['studentId'] ?: $member['id'], $member['id'], $trainerId]);
    return (bool)$aStmt2->fetchColumn();
}

/**
 * Authorise the caller for a member's BMI data. Members may only access their own linked record;
 * trainers/staff need explicit assignment/branch alignment. Blood pressure is staff-only.
 */
function oxyfitBmiAuthorizeMemberAccess(PDO $db, array $user, string $instId, string $memberId, bool $write = false): void {
    $role = oxyfitPlatformUserRole($user);
    if (isRootUser($user)) return;
    if ((string)($user['institutionId'] ?? 'inst_default') !== $instId) {
        jsonError('403 Forbidden. Cross-tenant BMI access denied.', 403);
    }
    if ($role === 'member') {
        if ($write && trim((string)($user['linkedStudentId'] ?? '')) === '') {
            jsonError('403 Forbidden. Your account is not linked to a member record.', 403);
        }
        $ids = oxyfitPtMemberIdentifiers($db, $user);
        $allowed = in_array($memberId, $ids, true);
        if (!$allowed) {
            $member = oxyfitBmiLoadMember($db, $instId, $memberId);
            if ($member) $allowed = in_array((string)($member['studentId'] ?? ''), $ids, true) || in_array((string)$member['id'], $ids, true);
        }
        if (!$allowed) {
            jsonError('403 Forbidden. You can only access your own BMI data.', 403);
        }
        return;
    }
    $member = oxyfitBmiLoadMember($db, $instId, $memberId);
    if (!$member) jsonError('Member not found in this organisation.', 404);
    if (!oxyfitPlatformCanAccessBranch($user, $instId, $member['branchId'])) {
        jsonError('403 Forbidden. Member belongs to a branch you cannot access.', 403);
    }
    if ($role === 'staff') {
        if (!oxyfitBmiInstructorAssigned($db, $instId, (string)($member['studentId'] ?: $member['id']), (string)$user['id'])) {
            jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can access this member\'s BMI data.', 403);
        }
    }
    if ($write) {
        if (!oxyfitBmiCanManage($user)) jsonError('403 Forbidden. BMI edit permission required.', 403);
    } else {
        if (!(in_array($role, ['root', 'admin', 'global_manager', 'branch_manager', 'staff'], true) || hasPermission($user, 'bmi', 'view'))) {
            jsonError('403 Forbidden. BMI view permission required.', 403);
        }
    }
}

function oxyfitBmiAudit(PDO $db, array $record, string $action, array $user, ?array $before, ?array $after, string $reason = ''): void {
    try {
        $db->prepare("INSERT INTO member_bmi_record_audit (id, institutionId, branchId, recordId, studentId, action, actorId, actorName, actorRole, reason, beforeJson, afterJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('bmiaud'), (string)($record['institutionId'] ?? 'inst_default'), $record['branchId'] ?? null,
                (string)($record['id'] ?? ''), (string)($record['studentId'] ?? ''), $action,
                (string)($user['id'] ?? ''), (string)($user['name'] ?? ($user['username'] ?? 'system')), (string)($user['role'] ?? ''),
                oxyfitSafeText($reason, 1000),
                $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                $after ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                date('c'),
            ]);
    } catch (Throwable $e) {
        error_log('[BmiAudit] ' . $e->getMessage());
    }
}

function oxyfitBmiParseCustomMeasurements($raw, array &$errors): ?array {
    if ($raw === null || $raw === '' || $raw === []) return null;
    if (!is_array($raw)) { $errors[] = 'Custom measurements must be a list.'; return null; }
    $out = [];
    foreach ($raw as $item) {
        if (count($out) >= 20) { $errors[] = 'A maximum of 20 custom measurements is allowed.'; break; }
        if (!is_array($item)) continue;
        $label = oxyfitSafeText($item['label'] ?? ($item['name'] ?? ''), 80);
        if ($label === '') continue;
        $value = $item['value'] ?? '';
        if (is_string($value)) $value = oxyfitSafeText($value, 200);
        elseif (!is_numeric($value) && !is_bool($value)) { $errors[] = "Custom measurement '{$label}' has an invalid value."; continue; }
        $unit = oxyfitSafeText($item['unit'] ?? '', 20);
        $out[] = ['label' => $label, 'value' => $value, 'unit' => $unit];
    }
    return $out ?: null;
}

function oxyfitBmiParseOptionalFloat($value, string $label, ?float $min, ?float $max, array &$errors): ?float {
    if ($value === null || $value === '') return null;
    if (!is_numeric($value)) { $errors[] = "{$label} must be a number."; return null; }
    $v = (float)$value;
    if (($min !== null && $v < $min) || ($max !== null && $v > $max)) {
        $errors[] = "{$label} is outside the valid range.";
        return null;
    }
    return $v;
}

function oxyfitBmiParseOptionalInt($value, string $label, int $min, int $max, array &$errors): ?int {
    if ($value === null || $value === '') return null;
    if (!is_numeric($value) || (float)$value != (int)$value) { $errors[] = "{$label} must be a whole number."; return null; }
    $v = (int)$value;
    if ($v < $min || $v > $max) { $errors[] = "{$label} must be between {$min} and {$max}."; return null; }
    return $v;
}

function oxyfitBmiRecordDto(array $row, array $meta = []): array {
    $age = oxyfitBmiAgeOnDate($row['dob'] ?? null, (string)$row['measuredDate']);
    $bmiVal = isset($row['bmi']) && $row['bmi'] !== null && $row['bmi'] !== '' && (float)$row['bmi'] > 0 ? (float)$row['bmi'] : null;
    $cls = oxyfitBmiClassify($bmiVal, $age);
    $forMember = !empty($meta['forMember']);
    $showTrainerComments = $meta['showTrainerComments'] ?? true;
    $showVitals = !$forMember || !empty($meta['showBloodPressureToMembers']);
    $heightCm = isset($row['heightCm']) && $row['heightCm'] !== null && (float)$row['heightCm'] > 0 ? (float)$row['heightCm'] : null;
    $weightKg = isset($row['weightKg']) && $row['weightKg'] !== null && (float)$row['weightKg'] > 0 ? (float)$row['weightKg'] : null;
    $bodyFatPct = isset($row['bodyFatPct']) && $row['bodyFatPct'] !== null ? (float)$row['bodyFatPct'] : null;
    $lean = isset($row['leanMassKg']) && $row['leanMassKg'] !== null ? (float)$row['leanMassKg'] : null;
    $derivedLean = $lean;
    if ($derivedLean === null && $weightKg !== null && $bodyFatPct !== null) {
        $derivedLean = round($weightKg * (1 - ($bodyFatPct / 100)), 2);
    }
    $custom = json_decode((string)($row['customMeasurementsJson'] ?? ''), true);
    if (!is_array($custom)) $custom = [];
    $dto = [
        'id' => $row['id'],
        'institutionId' => $row['institutionId'],
        'branchId' => $row['branchId'],
        'studentId' => $row['studentId'],
        'memberName' => $row['memberName'] ?? '',
        'measuredDate' => $row['measuredDate'],
        'measuredTime' => $row['measuredTime'] ?? null,
        'measuredAt' => $row['measuredAt'] ?? ($row['measuredDate'] . 'T' . ($row['measuredTime'] ?? '00:00')),
        'heightCm' => $heightCm,
        'weightKg' => $weightKg,
        'bmi' => $bmiVal,
        'heightUnit' => $row['heightUnit'] ?? 'cm',
        'weightUnit' => $row['weightUnit'] ?? 'kg',
        'rawHeight' => isset($row['rawHeight']) && $row['rawHeight'] !== null ? (float)$row['rawHeight'] : null,
        'rawWeight' => isset($row['rawWeight']) && $row['rawWeight'] !== null ? (float)$row['rawWeight'] : null,
        'waistCm' => isset($row['waistCm']) && $row['waistCm'] !== null ? (float)$row['waistCm'] : null,
        'hipCm' => isset($row['hipCm']) && $row['hipCm'] !== null ? (float)$row['hipCm'] : null,
        'waistHipRatio' => isset($row['waistHipRatio']) && $row['waistHipRatio'] !== null ? (float)$row['waistHipRatio'] : null,
        'bodyFatPct' => $bodyFatPct,
        'leanMassKg' => $lean,
        'derivedLeanMassKg' => $derivedLean,
        'muscleMassKg' => isset($row['muscleMassKg']) && $row['muscleMassKg'] !== null ? (float)$row['muscleMassKg'] : null,
        'bodyWaterPct' => isset($row['bodyWaterPct']) && $row['bodyWaterPct'] !== null ? (float)$row['bodyWaterPct'] : null,
        'boneMassKg' => isset($row['boneMassKg']) && $row['boneMassKg'] !== null ? (float)$row['boneMassKg'] : null,
        'restingHeartRate' => isset($row['restingHeartRate']) && $row['restingHeartRate'] !== null ? (int)$row['restingHeartRate'] : null,
        'bpSystolic' => $showVitals && isset($row['bpSystolic']) && $row['bpSystolic'] !== null ? (int)$row['bpSystolic'] : null,
        'bpDiastolic' => $showVitals && isset($row['bpDiastolic']) && $row['bpDiastolic'] !== null ? (int)$row['bpDiastolic'] : null,
        'bloodPressureHidden' => !$showVitals && (!empty($row['bpSystolic']) || !empty($row['bpDiastolic'])),
        'customMeasurements' => $custom,
        'source' => $row['source'] ?? 'manual',
        'deviceMethod' => $row['deviceMethod'] ?? '',
        'notes' => $row['notes'] ?? '',
        'trainerComment' => ($showTrainerComments && isset($row['trainerComment'])) ? (string)$row['trainerComment'] : '',
        'trainerId' => $row['trainerId'] ?? null,
        'trainerName' => $row['trainerName'] ?? null,
        'recordedBy' => $row['recordedBy'] ?? null,
        'recordedByName' => $meta['recordedByName'] ?? null,
        'createdAt' => $row['createdAt'] ?? '',
        'updatedAt' => $row['updatedAt'] ?? null,
        'ageOnDate' => $age,
        'classification' => $cls,
        'chart' => [
            'label' => date('M Y', strtotime((string)$row['measuredDate'])),
            'date' => $row['measuredDate'],
            'bmi' => $bmiVal,
            'weightKg' => $weightKg,
            'bodyFatPct' => $bodyFatPct,
            'waistCm' => isset($row['waistCm']) && $row['waistCm'] !== null ? (float)$row['waistCm'] : null,
            'waistHipRatio' => isset($row['waistHipRatio']) && $row['waistHipRatio'] !== null ? (float)$row['waistHipRatio'] : null,
            'leanMassKg' => $derivedLean,
        ],
    ];
    return $dto;
}

function oxyfitBmiBuildComparisons(array $chronological): array {
    $bucket = static function (string $date, string $period) {
        $ts = strtotime($date);
        if (!$ts) return '';
        if ($period === 'monthly') return date('Y-m', $ts);
        if ($period === 'quarterly') return date('Y', $ts) . '-Q' . (int)ceil((int)date('n', $ts) / 3);
        return date('Y', $ts);
    };
    $metric = static function (array $rec, string $key): ?float {
        if ($key === 'lean') {
            return $rec['derivedLeanMassKg'] ?? ($rec['leanMassKg'] ?? null);
        }
        $v = $rec[$key] ?? null;
        return $v !== null && $v !== '' ? (float)$v : null;
    };
    $out = ['monthly' => [], 'quarterly' => [], 'yearly' => []];
    foreach (['monthly', 'quarterly', 'yearly'] as $period) {
        $groups = [];
        foreach ($chronological as $rec) {
            $key = $bucket((string)$rec['measuredDate'], $period);
            if ($key === '') continue;
            $groups[$key][] = $rec;
        }
        foreach ($groups as $key => $items) {
            $first = $items[0];
            $last = $items[count($items) - 1];
            $entry = [
                'period' => $key,
                'count' => count($items),
                'startDate' => $first['measuredDate'],
                'endDate' => $last['measuredDate'],
                'firstWeightKg' => $metric($first, 'weightKg'),
                'lastWeightKg' => $metric($last, 'weightKg'),
                'weightChange' => null,
                'weightChangePct' => null,
                'firstBmi' => $metric($first, 'bmi'),
                'lastBmi' => $metric($last, 'bmi'),
                'bmiChange' => null,
                'firstBodyFatPct' => $metric($first, 'bodyFatPct'),
                'lastBodyFatPct' => $metric($last, 'bodyFatPct'),
                'bodyFatChange' => null,
                'firstLeanMassKg' => $metric($first, 'lean'),
                'lastLeanMassKg' => $metric($last, 'lean'),
                'leanMassChange' => null,
                'firstWaistCm' => $metric($first, 'waistCm'),
                'lastWaistCm' => $metric($last, 'waistCm'),
                'waistChange' => null,
                'firstWhr' => $metric($first, 'waistHipRatio'),
                'lastWhr' => $metric($last, 'waistHipRatio'),
                'whrChange' => null,
            ];
            $delta = static function (?float $a, ?float $b, int $dec = 2): ?float {
                return ($a !== null && $b !== null) ? round($b - $a, $dec) : null;
            };
            $entry['weightChange'] = $delta($entry['firstWeightKg'], $entry['lastWeightKg']);
            $entry['weightChangePct'] = ($entry['firstWeightKg'] !== null && $entry['firstWeightKg'] > 0 && $entry['weightChange'] !== null)
                ? round(($entry['weightChange'] / $entry['firstWeightKg']) * 100, 2) : null;
            $entry['bmiChange'] = $delta($entry['firstBmi'], $entry['lastBmi']);
            $entry['bodyFatChange'] = $delta($entry['firstBodyFatPct'], $entry['lastBodyFatPct'], 1);
            $entry['leanMassChange'] = $delta($entry['firstLeanMassKg'], $entry['lastLeanMassKg']);
            $entry['waistChange'] = $delta($entry['firstWaistCm'], $entry['lastWaistCm'], 1);
            $entry['whrChange'] = $delta($entry['firstWhr'], $entry['lastWhr']);
            $out[$period][] = $entry;
        }
    }
    return $out;
}

function oxyfitBmiResolveRecorderNames(PDO $db, array $rows): array {
    $ids = [];
    foreach ($rows as $r) {
        if (!empty($r['recordedBy'])) $ids[] = (string)$r['recordedBy'];
    }
    $ids = array_values(array_unique($ids));
    if (empty($ids)) return [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT id, name, username FROM users WHERE id IN ($in)");
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) $map[(string)$u['id']] = (string)($u['name'] ?: $u['username']);
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

function oxyfitBmiFetchGoals(PDO $db, string $instId, string $studentId, bool $activeOnly = false): array {
    try {
        $sql = "SELECT * FROM member_bmi_goals WHERE institutionId = ? AND studentId = ?" . ($activeOnly ? " AND status = 'active'" : '') . " ORDER BY createdAt DESC LIMIT 100";
        $stmt = $db->prepare($sql);
        $stmt->execute([$instId, $studentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function oxyfitBmiGoalDto(array $g, ?array $latest = null): array {
    $goalType = $g['goalType'] ?? 'weight';
    $metricMap = [
        'weight' => 'weightKg', 'bmi' => 'bmi', 'waist' => 'waistCm', 'hip' => 'hipCm',
        'body_fat' => 'bodyFatPct', 'lean_mass' => 'derivedLeanMassKg', 'whr' => 'waistHipRatio',
    ];
    $current = null;
    if ($latest && isset($metricMap[$goalType])) $current = $latest[$metricMap[$goalType]] ?? null;
    $target = isset($g['targetValue']) && $g['targetValue'] !== null ? (float)$g['targetValue'] : null;
    $progressPct = null;
    if ($current !== null && $target !== null && $g['startValue'] !== null && $g['startValue'] !== '' && (float)$g['startValue'] != $target) {
        $start = (float)$g['startValue'];
        $progressPct = round((($current - $start) / ($target - $start)) * 100, 1);
        $progressPct = max(0, min(100, $progressPct));
    }
    return [
        'id' => $g['id'], 'studentId' => $g['studentId'], 'memberName' => $g['memberName'] ?? '',
        'goalType' => $goalType, 'targetValue' => $target,
        'targetDate' => $g['targetDate'] ?? null, 'startValue' => isset($g['startValue']) && $g['startValue'] !== null ? (float)$g['startValue'] : null,
        'status' => $g['status'] ?? 'active', 'notes' => $g['notes'] ?? '',
        'currentValue' => $current, 'progressPct' => $progressPct,
        'createdBy' => $g['createdBy'] ?? '', 'createdAt' => $g['createdAt'] ?? '', 'updatedAt' => $g['updatedAt'] ?? null,
    ];
}

function oxyfitHandleBmiRoutes(PDO $db, string $path, string $method): void {
    if ($path === '/bmi/settings') {
        $user = requireAuth();
        $role = oxyfitPlatformUserRole($user);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $settings = oxyfitBmiTenantSettings($db, $instId);
            if ($role === 'member') {
                $settings = [
                    'allowMemberRecord' => !empty($settings['allowMemberRecord']),
                    'allowMemberEdit' => !empty($settings['allowMemberEdit']),
                    'showTrainerComments' => !empty($settings['showTrainerComments']),
                    'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers']),
                ];
            }
            jsonResponse(['success' => true, 'settings' => $settings]);
        }
        if ($method === 'PUT' || $method === 'POST') {
            if (!in_array($role, ['root', 'admin', 'global_manager', 'branch_manager'], true)) {
                jsonError('403 Forbidden. Only authorised managers can change BMI settings.', 403);
            }
            $body = getJsonBody();
            $settings = [
                'allowMemberRecord' => filter_var($body['allowMemberRecord'] ?? true, FILTER_VALIDATE_BOOLEAN) === true,
                'allowMemberEdit' => filter_var($body['allowMemberEdit'] ?? false, FILTER_VALIDATE_BOOLEAN) === true,
                'showTrainerComments' => filter_var($body['showTrainerComments'] ?? true, FILTER_VALIDATE_BOOLEAN) === true,
                'showBloodPressureToMembers' => filter_var($body['showBloodPressureToMembers'] ?? false, FILTER_VALIDATE_BOOLEAN) === true,
                'requireStaffApproval' => false,
            ];
            $saved = oxyfitBmiSaveTenantSettings($db, $instId, $settings);
            logAudit('bmi', 'bmi_settings_updated', 'config', 'bmiTenantSettings', 'BMI tenant policy updated.', $settings, $user, $instId, null);
            jsonResponse(['success' => true, 'settings' => $saved, 'message' => 'BMI settings saved.']);
        }
    }

    if ($path === '/bmi/preferences') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            jsonResponse(['success' => true, 'preferences' => oxyfitBmiPreferences($db, $instId, (string)$user['id'])]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $body = getJsonBody();
            $unitSystem = strtolower(trim((string)($body['unitSystem'] ?? 'metric')));
            if (!in_array($unitSystem, ['metric', 'imperial'], true)) jsonError('Unit system must be metric or imperial.', 400);
            $locale = oxyfitSafeText($body['locale'] ?? 'en-IN', 20);
            if (!preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z]{2,4})?$/', $locale)) $locale = 'en-IN';
            $dateFormat = oxyfitSafeText($body['dateFormat'] ?? 'YYYY-MM-DD', 20);
            if (!in_array($dateFormat, ['YYYY-MM-DD', 'DD/MM/YYYY', 'MM/DD/YYYY', 'DD MMM YYYY'], true)) $dateFormat = 'YYYY-MM-DD';
            $existing = $db->prepare("SELECT id FROM member_bmi_preferences WHERE institutionId = ? AND userId = ? LIMIT 1");
            $existing->execute([$instId, (string)$user['id']]);
            $pid = $existing->fetchColumn();
            $now = date('c');
            if ($pid) {
                $db->prepare("UPDATE member_bmi_preferences SET unitSystem = ?, locale = ?, dateFormat = ?, updatedAt = ? WHERE id = ?")
                    ->execute([$unitSystem, $locale, $dateFormat, $now, $pid]);
            } else {
                $db->prepare("INSERT INTO member_bmi_preferences (id, institutionId, userId, unitSystem, locale, dateFormat, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([generateUuid('bmipref'), $instId, (string)$user['id'], $unitSystem, $locale, $dateFormat, $now]);
            }
            jsonResponse(['success' => true, 'preferences' => ['unitSystem' => $unitSystem, 'locale' => $locale, 'dateFormat' => $dateFormat], 'message' => 'Preferences saved.']);
        }
    }

    if ($path === '/bmi/goals') {
        $user = requireAuth();
        $role = oxyfitPlatformUserRole($user);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        $resolveMember = static function () use ($db, $user, $role, $instId, $method) {
            $body = in_array($method, ['GET', 'DELETE'], true) ? $_GET : getJsonBody();
            $memberId = trim((string)($body['studentId'] ?? ($body['memberId'] ?? '')));
            if ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if ($memberId === '') $memberId = $ids[0] ?? '';
                if ($memberId === '' || !in_array($memberId, $ids, true)) {
                    $member = oxyfitBmiLoadMember($db, $instId, $memberId);
                    if (!$member || (!in_array((string)$member['id'], $ids, true) && !in_array((string)$member['studentId'], $ids, true))) {
                        jsonError('403 Forbidden. You can only manage your own goals.', 403);
                    }
                }
                $member = oxyfitBmiLoadMember($db, $instId, $memberId);
                if (!$member) jsonError('Member record not found.', 404);
                return [$member, $body];
            }
            if ($memberId === '') jsonError('Member is required.', 400);
            oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
            $member = oxyfitBmiLoadMember($db, $instId, $memberId);
            if (!$member) jsonError('Member not found in this organisation.', 404);
            return [$member, $body];
        };
        if ($method === 'GET') {
            [$member] = $resolveMember();
            $goals = oxyfitBmiFetchGoals($db, $instId, (string)($member['studentId'] ?: $member['id']));
            $latestRows = $db->prepare("SELECT * FROM member_bmi_records WHERE institutionId = ? AND studentId = ? AND COALESCE(isDeleted,0) = 0 ORDER BY measuredDate DESC, COALESCE(measuredTime,'00:00') DESC, createdAt DESC LIMIT 1");
            $latestRows->execute([$instId, (string)($member['studentId'] ?: $member['id'])]);
            $latestRow = $latestRows->fetch(PDO::FETCH_ASSOC) ?: null;
            $latest = $latestRow ? oxyfitBmiRecordDto(array_merge($latestRow, ['dob' => $member['dob'] ?? null]), ['forMember' => $role === 'member']) : null;
            jsonResponse(['success' => true, 'goals' => array_map(static fn($g) => oxyfitBmiGoalDto($g, $latest), $goals)]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            [$member, $body] = $resolveMember();
            $studentId = (string)($member['studentId'] ?: $member['id']);
            $goalType = strtolower(trim((string)($body['goalType'] ?? ($body['type'] ?? 'weight'))));
            if (!in_array($goalType, ['weight', 'bmi', 'waist', 'hip', 'body_fat', 'lean_mass', 'whr', 'other'], true)) jsonError('Invalid goal type.', 400);
            $errors = [];
            $targetValue = $body['targetValue'] ?? null;
            if (is_numeric($targetValue) && (float)$targetValue >= 0 && (float)$targetValue <= 1000) $targetValue = round((float)$targetValue, 2);
            else $errors[] = 'Target value must be a valid number.';
            $targetDate = trim((string)($body['targetDate'] ?? ''));
            if ($targetDate !== '' && !oxyfitPtValidDate($targetDate)) $errors[] = 'Target date must be valid YYYY-MM-DD.';
            $startValue = $body['startValue'] ?? null;
            if ($startValue !== null && $startValue !== '') {
                if (!is_numeric($startValue)) $errors[] = 'Start value must be numeric.';
                else $startValue = round((float)$startValue, 2);
            } else $startValue = null;
            $status = strtolower(trim((string)($body['status'] ?? 'active')));
            if (!in_array($status, ['active', 'achieved', 'paused', 'cancelled'], true)) $status = 'active';
            $notes = oxyfitSafeText($body['notes'] ?? '', 1000);
            if (!empty($errors)) jsonError(implode(' ', array_unique($errors)), 400);
            $now = date('c');
            if ($method === 'PUT') {
                $id = trim((string)($body['id'] ?? ''));
                if ($id === '') jsonError('Goal ID is required.', 400);
                $stmt = $db->prepare("SELECT * FROM member_bmi_goals WHERE id = ? AND institutionId = ? LIMIT 1");
                $stmt->execute([$id, $instId]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$existing) jsonError('Goal not found.', 404);
                if ((string)$existing['studentId'] !== $studentId) jsonError('403 Forbidden. Goal belongs to another member.', 403);
                $db->prepare("UPDATE member_bmi_goals SET goalType = ?, targetValue = ?, targetDate = ?, startValue = ?, status = ?, notes = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                    ->execute([$goalType, $targetValue, $targetDate !== '' ? $targetDate : null, $startValue, $status, $notes, (string)($user['id'] ?? ''), $now, $id]);
                $gid = $id;
            } else {
                $gid = generateUuid('bmigoal');
                $branchId = $member['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId);
                $db->prepare("INSERT INTO member_bmi_goals (id, institutionId, branchId, studentId, memberName, goalType, targetValue, targetDate, startValue, status, notes, createdBy, updatedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$gid, $instId, $branchId, $studentId, $member['name'] ?? '', $goalType, $targetValue, $targetDate !== '' ? $targetDate : null, $startValue, $status, $notes, (string)($user['id'] ?? ''), (string)($user['id'] ?? ''), $now, $now]);
            }
            logAudit('bmi', $method === 'PUT' ? 'bmi_goal_updated' : 'bmi_goal_created', 'member_bmi_goal', $gid, "BMI goal {$goalType} saved for member {$studentId}.", ['targetValue' => $targetValue], $user, $instId, $member['branchId'] ?? null);
            $stmt = $db->prepare("SELECT * FROM member_bmi_goals WHERE id = ?");
            $stmt->execute([$gid]);
            jsonResponse(['success' => true, 'goal' => oxyfitBmiGoalDto($stmt->fetch(PDO::FETCH_ASSOC)), 'message' => 'Goal saved.']);
        }
        if ($method === 'DELETE') {
            [$member] = $resolveMember();
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('Goal ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM member_bmi_goals WHERE id = ? AND institutionId = ? LIMIT 1");
            $stmt->execute([$id, $instId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) jsonError('Goal not found.', 404);
            if ((string)$existing['studentId'] !== (string)($member['studentId'] ?: $member['id'])) jsonError('403 Forbidden. Goal belongs to another member.', 403);
            $db->prepare("UPDATE member_bmi_goals SET status = 'cancelled', updatedBy = ?, updatedAt = ? WHERE id = ?")->execute([(string)($user['id'] ?? ''), date('c'), $id]);
            jsonResponse(['success' => true, 'message' => 'Goal cancelled.']);
        }
    }

    if ($path === '/bmi/record-history' && $method === 'GET') {
        $user = requireAuth();
        $role = oxyfitPlatformUserRole($user);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        $recordId = trim((string)($_GET['recordId'] ?? ($_GET['id'] ?? '')));
        $memberId = trim((string)($_GET['studentId'] ?? ($_GET['memberId'] ?? '')));
        if ($role === 'member') {
            $ids = oxyfitPtMemberIdentifiers($db, $user);
            if ($memberId === '') $memberId = $ids[0] ?? '';
            if ($memberId === '' || !in_array($memberId, $ids, true)) jsonError('403 Forbidden. You can only view your own audit history.', 403);
            oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
        } elseif ($memberId !== '') {
            oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
        }
        $where = ['institutionId = ?'];
        $params = [$instId];
        if ($recordId !== '') { $where[] = 'recordId = ?'; $params[] = $recordId; }
        if ($memberId !== '') { $where[] = 'studentId = ?'; $params[] = $memberId; }
        if ($recordId === '' && $memberId === '') jsonError('Record or member is required.', 400);
        $stmt = $db->prepare("SELECT * FROM member_bmi_record_audit WHERE " . implode(' AND ', $where) . " ORDER BY createdAt DESC LIMIT 500");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['before'] = $r['beforeJson'] ? json_decode((string)$r['beforeJson'], true) : null;
            $r['after'] = $r['afterJson'] ? json_decode((string)$r['afterJson'], true) : null;
            unset($r['beforeJson'], $r['afterJson']);
        }
        unset($r);
        jsonResponse(['success' => true, 'history' => $rows]);
    }

    if ($path === '/bmi/records') {
        if ($method === 'GET') {
            $user = requireAuth();
            $role = oxyfitPlatformUserRole($user);
            $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
            $settings = oxyfitBmiTenantSettings($db, $instId);
            $memberId = trim((string)($_GET['studentId'] ?? ($_GET['memberId'] ?? '')));
            $memberDob = null;
            if ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if ($memberId !== '' && !in_array($memberId, $ids, true)) jsonError('403 Forbidden. You can only access your own BMI data.', 403);
                if ($memberId === '' && empty($ids)) {
                    jsonResponse([
                        'success' => true, 'records' => [], 'series' => [], 'summary' => null,
                        'comparisons' => ['monthly' => [], 'quarterly' => [], 'yearly' => []],
                        'goals' => [], 'preferences' => oxyfitBmiPreferences($db, $instId, (string)$user['id']),
                        'formula' => 'BMI = Weight (kg) / Height (m)²', 'safeguards' => oxyfitBmiSafeguards(),
                        'settings' => ['allowMemberRecord' => !empty($settings['allowMemberRecord']), 'allowMemberEdit' => !empty($settings['allowMemberEdit']), 'showTrainerComments' => !empty($settings['showTrainerComments']), 'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers'])],
                    ]);
                }
                if ($memberId === '') $memberId = $ids[0];
                oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
            } else {
                if ($memberId !== '') {
                    oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
                } elseif (!isRootUser($user)) {
                    if (!(in_array($role, ['admin', 'global_manager', 'branch_manager', 'staff'], true) || hasPermission($user, 'bmi', 'view'))) {
                        jsonError('403 Forbidden. BMI view permission required.', 403);
                    }
                }
            }
            $where = ['institutionId = ?', 'COALESCE(isDeleted,0) = 0'];
            $params = [$instId];
            if ($memberId !== '') {
                $member = oxyfitBmiLoadMember($db, $instId, $memberId);
                $canonicalId = $member ? (string)($member['studentId'] ?: $member['id']) : $memberId;
                $where[] = '(studentId = ? OR studentId = ?)';
                $params[] = $canonicalId;
                $params[] = $member ? (string)$member['id'] : $memberId;
                if ($member) $memberDob = $member['dob'] ?? null;
                $memberId = $canonicalId;
            }
            if (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['from'])) { $where[] = 'measuredDate >= ?'; $params[] = (string)$_GET['from']; }
            if (!empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['to'])) { $where[] = 'measuredDate <= ?'; $params[] = (string)$_GET['to']; }
            if ($memberId === '' && !isRootUser($user) && !oxyfitPlatformIsTenantWide($user)) {
                $allowed = getScopedBranchIds($user, $db);
                if ($allowed !== null) {
                    if (empty($allowed)) $where[] = '1=0';
                    else { $in = implode(',', array_fill(0, count($allowed), '?')); $where[] = "branchId IN ($in)"; foreach ($allowed as $b) $params[] = $b; }
                }
            }
            if ($memberId === '' && $role === 'staff') {
                $where[] = 'trainerId = ?';
                $params[] = (string)$user['id'];
            }
            $stmt = $db->prepare("SELECT * FROM member_bmi_records WHERE " . implode(' AND ', $where) . " ORDER BY measuredDate DESC, COALESCE(measuredTime,'00:00') DESC, createdAt DESC LIMIT 2000");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $recorderNames = oxyfitBmiResolveRecorderNames($db, $rows);
            $memberDobs = [];
            $records = [];
            foreach ($rows as $r) {
                if (!isset($r['dob'])) {
                    if (!isset($memberDobs[$r['studentId']])) {
                        $m = oxyfitBmiLoadMember($db, $instId, (string)$r['studentId']);
                        $memberDobs[$r['studentId']] = $m['dob'] ?? null;
                    }
                    $r['dob'] = $memberDobs[$r['studentId']];
                }
                $records[] = oxyfitBmiRecordDto($r, [
                    'forMember' => $role === 'member',
                    'showTrainerComments' => !empty($settings['showTrainerComments']),
                    'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers']),
                    'recordedByName' => $recorderNames[(string)($r['recordedBy'] ?? '')] ?? null,
                ]);
            }
            $sortedAsc = array_reverse($records);
            $summaryRecords = $records;
            if ($memberId === '' && !empty($records)) {
                $anchorStudent = (string)($records[0]['studentId'] ?? '');
                if ($anchorStudent !== '') {
                    $summaryRecords = array_values(array_filter($records, static fn($rec) => (string)($rec['studentId'] ?? '') === $anchorStudent));
                    $sortedAsc = array_reverse($summaryRecords);
                }
            }
            $series = array_map(static function ($rec) {
                return [
                    'date' => $rec['measuredDate'], 'measuredAt' => $rec['measuredAt'], 'bmi' => $rec['bmi'],
                    'weightKg' => $rec['weightKg'], 'heightCm' => $rec['heightCm'], 'waistCm' => $rec['waistCm'],
                    'hipCm' => $rec['hipCm'], 'waistHipRatio' => $rec['waistHipRatio'],
                    'bodyFatPct' => $rec['bodyFatPct'], 'leanMassKg' => $rec['derivedLeanMassKg'] ?? $rec['leanMassKg'],
                    'muscleMassKg' => $rec['muscleMassKg'], 'bodyWaterPct' => $rec['bodyWaterPct'],
                ];
            }, $sortedAsc);
            $comparisons = oxyfitBmiBuildComparisons($sortedAsc);
            $current = $summaryRecords[0] ?? null;
            $previous = $summaryRecords[1] ?? null;
            $summary = null;
            if ($current) {
                $pctChange = null;
                if ($previous && $previous['weightKg'] !== null && $previous['weightKg'] > 0 && $current['weightKg'] !== null) {
                    $pctChange = round((($current['weightKg'] - $previous['weightKg']) / $previous['weightKg']) * 100, 2);
                }
                $diff = static function ($a, $b): ?float {
                    return ($a !== null && $b !== null) ? round((float)$a - (float)$b, 2) : null;
                };
                $summary = [
                    'count' => count($summaryRecords),
                    'totalCount' => count($records),
                    'memberId' => $current['studentId'] ?? null,
                    'memberName' => $current['memberName'] ?? null,
                    'current' => $current,
                    'previous' => $previous,
                    'bmiDelta' => $previous ? (($current['bmi'] !== null && $previous['bmi'] !== null) ? round($current['bmi'] - $previous['bmi'], 2) : null) : null,
                    'weightDelta' => $previous ? (($current['weightKg'] !== null && $previous['weightKg'] !== null) ? round($current['weightKg'] - $previous['weightKg'], 2) : null) : null,
                    'weightChangePct' => $pctChange,
                    'bodyFatDelta' => $previous ? $diff($current['bodyFatPct'], $previous['bodyFatPct']) : null,
                    'leanMassDelta' => $previous ? $diff($current['derivedLeanMassKg'] ?? $current['leanMassKg'], $previous['derivedLeanMassKg'] ?? $previous['leanMassKg']) : null,
                    'waistDelta' => $previous ? $diff($current['waistCm'], $previous['waistCm']) : null,
                    'whrDelta' => $previous ? $diff($current['waistHipRatio'], $previous['waistHipRatio']) : null,
                    'latestDate' => $current['measuredDate'],
                    'series' => $series,
                    'monthly' => $series,
                ];
            }
            $goals = [];
            if ($memberId !== '' && $current) {
                $goals = array_map(static fn($g) => oxyfitBmiGoalDto($g, $current), oxyfitBmiFetchGoals($db, $instId, $memberId));
            }
            jsonResponse([
                'success' => true,
                'records' => $records,
                'series' => $series,
                'comparisons' => $comparisons,
                'summary' => $summary,
                'goals' => $goals,
                'preferences' => oxyfitBmiPreferences($db, $instId, (string)$user['id']),
                'formula' => 'BMI = Weight (kg) / Height (m)²',
                'formulaNotes' => [
                    'BMI' => 'Weight (kg) / Height (m)²',
                    'Waist-to-hip ratio' => 'Waist circumference / Hip circumference',
                    'Weight change' => 'Current weight − previous weight',
                    'Weight change %' => '(Weight change / Previous weight) × 100',
                    'Lean mass (derived)' => 'Weight × (1 − Body fat % / 100) when body fat % is available',
                ],
                'safeguards' => oxyfitBmiSafeguards(),
                'settings' => [
                    'allowMemberRecord' => !empty($settings['allowMemberRecord']),
                    'allowMemberEdit' => !empty($settings['allowMemberEdit']),
                    'showTrainerComments' => !empty($settings['showTrainerComments']),
                    'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers']),
                ],
            ]);
        }

        if ($method === 'POST') {
            $user = requireAuth();
            $body = getJsonBody();
            $role = oxyfitPlatformUserRole($user);
            $instId = isRootUser($user) ? (trim((string)($body['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
            $settings = oxyfitBmiTenantSettings($db, $instId);
            $memberRef = trim((string)($body['studentId'] ?? ($body['memberId'] ?? '')));
            if ($role === 'member') {
                $ids = oxyfitPtMemberIdentifiers($db, $user);
                if ($memberRef === '') $memberRef = $ids[0] ?? '';
                if ($memberRef === '' || !in_array($memberRef, $ids, true)) jsonError('403 Forbidden. You can only record your own BMI.', 403);
                if (empty($settings['allowMemberRecord'])) jsonError('403 Forbidden. Member self-recording is disabled for this organisation.', 403);
                if ((isset($body['bpSystolic']) && $body['bpSystolic'] !== '') || (isset($body['bpDiastolic']) && $body['bpDiastolic'] !== '')) {
                    jsonError('403 Forbidden. Blood pressure can only be recorded by authorised staff.', 403);
                }
            }
            if ($memberRef === '') jsonError('Member is required.', 400);
            oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberRef, true);
            $member = oxyfitBmiLoadMember($db, $instId, $memberRef);
            if (!$member) jsonError('Member not found in this organisation.', 404);
            $canonicalStudentId = (string)($member['studentId'] ?: $member['id']);
            $errors = [];
            $measuredDate = trim((string)($body['measuredDate'] ?? ($body['date'] ?? date('Y-m-d'))));
            if (!oxyfitPtValidDate($measuredDate)) $errors[] = 'Measurement date must be a valid YYYY-MM-DD date.';
            else {
                if ($measuredDate > date('Y-m-d')) $errors[] = 'Measurement date cannot be in the future.';
                if ($measuredDate < '1900-01-01') $errors[] = 'Measurement date is out of range.';
            }
            $measuredTime = trim((string)($body['measuredTime'] ?? ($body['time'] ?? '')));
            if ($measuredTime !== '' && !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $measuredTime)) {
                $errors[] = 'Measurement time must be HH:MM (24-hour).';
                $measuredTime = '';
            }
            $m = oxyfitBmiNormalizeMeasurements($body, $errors);
            $waistUnit = strtolower(trim((string)($body['waistUnit'] ?? 'cm')));
            $hipUnit = strtolower(trim((string)($body['hipUnit'] ?? 'cm')));
            if (!in_array($waistUnit, ['cm', 'in'], true)) { $errors[] = 'Waist unit must be cm or in.'; $waistUnit = 'cm'; }
            if (!in_array($hipUnit, ['cm', 'in'], true)) { $errors[] = 'Hip unit must be cm or in.'; $hipUnit = 'cm'; }
            $waistCm = oxyfitBmiParseOptionalFloat($body['waistCm'] ?? ($body['waist'] ?? null), 'Waist measurement', 10, 300, $errors);
            if ($waistCm !== null && $waistUnit === 'in' && array_key_exists('waist', $body)) $waistCm = round($waistCm * 2.54, 1);
            $hipCm = oxyfitBmiParseOptionalFloat($body['hipCm'] ?? ($body['hip'] ?? null), 'Hip measurement', 10, 400, $errors);
            if ($hipCm !== null && $hipUnit === 'in' && array_key_exists('hip', $body)) $hipCm = round($hipCm * 2.54, 1);
            $massUnit = strtolower(trim((string)($body['massUnit'] ?? 'kg')));
            if (!in_array($massUnit, ['kg', 'lb'], true)) { $errors[] = 'Mass unit must be kg or lb.'; $massUnit = 'kg'; }
            $massFactor = $massUnit === 'lb' ? 0.45359237 : 1;
            $bodyFatPct = oxyfitBmiParseOptionalFloat($body['bodyFatPct'] ?? ($body['bodyFat'] ?? null), 'Body fat percentage', 2, 80, $errors);
            $leanMassKg = oxyfitBmiParseOptionalFloat($body['leanMassKg'] ?? ($body['leanMass'] ?? null), 'Lean mass', 0.1, 650, $errors);
            if ($leanMassKg !== null) $leanMassKg = oxyfitBmiRound($leanMassKg * $massFactor, 2);
            $muscleMassKg = oxyfitBmiParseOptionalFloat($body['muscleMassKg'] ?? ($body['muscleMass'] ?? null), 'Muscle mass', 0.1, 650, $errors);
            if ($muscleMassKg !== null) $muscleMassKg = oxyfitBmiRound($muscleMassKg * $massFactor, 2);
            $boneMassKg = oxyfitBmiParseOptionalFloat($body['boneMassKg'] ?? ($body['boneMass'] ?? null), 'Bone mass', 0.1, 20, $errors);
            if ($boneMassKg !== null) $boneMassKg = oxyfitBmiRound($boneMassKg * $massFactor, 2);
            $bodyWaterPct = oxyfitBmiParseOptionalFloat($body['bodyWaterPct'] ?? ($body['bodyWater'] ?? null), 'Body water percentage', 20, 80, $errors);
            $restingHr = oxyfitBmiParseOptionalInt($body['restingHeartRate'] ?? null, 'Resting heart rate', 20, 250, $errors);
            $bpSys = null; $bpDia = null;
            if ($role !== 'member') {
                $bpSys = oxyfitBmiParseOptionalInt($body['bpSystolic'] ?? null, 'Systolic blood pressure', 50, 260, $errors);
                $bpDia = oxyfitBmiParseOptionalInt($body['bpDiastolic'] ?? null, 'Diastolic blood pressure', 30, 160, $errors);
                if (($bpSys === null) !== ($bpDia === null)) $errors[] = 'Provide both systolic and diastolic blood pressure together.';
                if ($bpSys !== null && $bpDia !== null && $bpSys <= $bpDia) $errors[] = 'Systolic blood pressure must be higher than diastolic pressure.';
            }
            $customMeasurements = oxyfitBmiParseCustomMeasurements($body['customMeasurements'] ?? ($body['measurements'] ?? null), $errors);
            $source = strtolower(trim((string)($body['source'] ?? 'manual')));
            if (!in_array($source, ['manual', 'trainer', 'member', 'device', 'clinic', 'import'], true)) $source = 'manual';
            // Member self-recordings are always attributed to source 'member'; staff cannot impersonate another source silently.
            if ($role === 'member') $source = 'member';
            $deviceMethod = oxyfitSafeText($body['deviceMethod'] ?? ($body['method'] ?? ''), 160);
            $notes = oxyfitSafeText($body['notes'] ?? '', 2000);
            $trainerComment = '';
            if ($role !== 'member') {
                $trainerComment = oxyfitSafeText($body['trainerComment'] ?? '', 2000);
            }
            $trainerId = null; $trainerName = null;
            $trainerRef = trim((string)($body['trainerId'] ?? ''));
            if ($role === 'staff') {
                $trainerId = (string)$user['id'];
                $trainerName = (string)($user['name'] ?? $user['username'] ?? '');
            } elseif ($role === 'member') {
                // Members always inherit their currently assigned trainer; client-supplied trainerId is ignored.
                try {
                    $aStmt = $db->prepare("SELECT trainerId, trainerName FROM pt_assignments WHERE institutionId = ? AND memberId = ? AND status = 'active' ORDER BY startDate DESC LIMIT 1");
                    $aStmt->execute([$instId, $canonicalStudentId]);
                    $a = $aStmt->fetch(PDO::FETCH_ASSOC);
                    if ($a) { $trainerId = $a['trainerId']; $trainerName = $a['trainerName']; }
                } catch (Throwable $e) {}
            } elseif ($trainerRef !== '') {
                $trainer = oxyfitPtLoadTrainer($db, $instId, $trainerRef);
                if (!$trainer) $errors[] = 'Selected trainer was not found.';
                elseif (!oxyfitPlatformCanAccessBranch($user, $instId, $trainer['branchId'])) $errors[] = 'Selected trainer belongs to a branch you cannot access.';
                else { $trainerId = $trainer['id']; $trainerName = $trainer['name']; }
            }
            if (!empty($errors)) jsonError(implode(' ', array_unique($errors)), 400, ['fieldErrors' => array_values(array_unique($errors))]);

            // BMI derivation: authoritative when height and weight are both supplied;
            // otherwise reuse the member's most recent recorded height for weight-only
            // follow-ups; never fabricate a value when neither is available.
            $heightCm = $m['heightCm'];
            $weightKg = $m['weightKg'];
            $bmi = oxyfitBmiCompute($weightKg, $heightCm);
            $bmiDerivedFromLatestHeight = false;
            if ($bmi === null && $weightKg !== null && $heightCm === null) {
                try {
                    $hStmt = $db->prepare("SELECT heightCm FROM member_bmi_records WHERE institutionId = ? AND studentId = ? AND COALESCE(isDeleted,0) = 0 AND heightCm IS NOT NULL AND heightCm > 0 ORDER BY measuredDate DESC, createdAt DESC LIMIT 1");
                    $hStmt->execute([$instId, $canonicalStudentId]);
                    $priorHeight = $hStmt->fetchColumn();
                    if ($priorHeight && (float)$priorHeight > 0) {
                        $heightCm = (float)$priorHeight;
                        $bmi = oxyfitBmiCompute($weightKg, $heightCm);
                        $bmiDerivedFromLatestHeight = $bmi !== null;
                    }
                } catch (Throwable $e) {}
            }
            if ($bmi === null && isset($body['bmi']) && $body['bmi'] !== '' && is_numeric($body['bmi'])) {
                $providedBmi = (float)$body['bmi'];
                if ($providedBmi < 5 || $providedBmi > 100) $errors[] = 'BMI must be between 5 and 100.';
                else $bmi = round($providedBmi, 2);
            }
            if (!empty($errors)) jsonError(implode(' ', array_unique($errors)), 400, ['fieldErrors' => array_values(array_unique($errors))]);
            if ($bmi !== null && ($bmi <= 0 || $bmi > 300)) jsonError('The height and weight combination produced an implausible BMI. Please verify the measurements.', 400);
            $hasAnyMetric = $heightCm !== null || $weightKg !== null || $bmi !== null || $waistCm !== null || $hipCm !== null
                || $bodyFatPct !== null || $leanMassKg !== null || $muscleMassKg !== null || $boneMassKg !== null
                || $bodyWaterPct !== null || $restingHr !== null || $bpSys !== null || !empty($customMeasurements);
            if (!$hasAnyMetric) jsonError('Enter at least one measurement (height, weight, BMI, waist, hip, body fat or body composition).', 400);
            $whr = oxyfitBmiComputeWhr($waistCm, $hipCm);
            $measuredAt = $measuredDate . 'T' . ($measuredTime !== '' ? $measuredTime : '00:00') . ':00';
            $branchId = $member['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId);
            $now = date('c');

            // One authoritative record per member per date/time; same-day updates are
            // audited so prior measurements are never silently overwritten.
            $dup = $db->prepare("SELECT * FROM member_bmi_records WHERE institutionId = ? AND studentId = ? AND measuredDate = ? AND COALESCE(measuredTime,'') = ? AND COALESCE(isDeleted,0) = 0 LIMIT 1");
            $dup->execute([$instId, $canonicalStudentId, $measuredDate, $measuredTime]);
            $existingRow = $dup->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($existingRow && $role === 'member' && empty($settings['allowMemberEdit'])) {
                jsonError('A measurement already exists for this date and time. Editing existing entries is disabled for members in this organisation.', 409);
            }
            $id = $existingRow['id'] ?? generateUuid('bmi');
            $beforeSnapshot = $existingRow ? oxyfitBmiRecordDto(array_merge($existingRow, ['dob' => $member['dob'] ?? null])) : null;
            if ($existingRow) {
                $db->prepare("UPDATE member_bmi_records SET branchId = ?, measuredTime = ?, measuredAt = ?, heightCm = ?, weightKg = ?, bmi = ?, heightUnit = ?, weightUnit = ?, rawHeight = ?, rawWeight = ?, waistCm = ?, hipCm = ?, waistHipRatio = ?, bodyFatPct = ?, leanMassKg = ?, muscleMassKg = ?, bodyWaterPct = ?, boneMassKg = ?, restingHeartRate = ?, bpSystolic = ?, bpDiastolic = ?, source = ?, deviceMethod = ?, customMeasurementsJson = ?, notes = ?, trainerComment = ?, trainerId = ?, trainerName = ?, recordedBy = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                    ->execute([$branchId, $measuredTime !== '' ? $measuredTime : null, $measuredAt, $heightCm, $weightKg, $bmi, $m['heightUnit'], $m['weightUnit'], $m['rawHeight'], $m['rawWeight'], $waistCm, $hipCm, $whr, $bodyFatPct, $leanMassKg, $muscleMassKg, $bodyWaterPct, $boneMassKg, $restingHr, $bpSys, $bpDia, $source, $deviceMethod !== '' ? $deviceMethod : null, $customMeasurements ? json_encode($customMeasurements, JSON_UNESCAPED_UNICODE) : null, $notes, $trainerComment !== '' ? $trainerComment : null, $trainerId, $trainerName, (string)($user['id'] ?? ''), (string)($user['id'] ?? ''), $now, $id]);
            } else {
                $memberUserId = null;
                try {
                    $uStmt = $db->prepare("SELECT id FROM users WHERE institutionId = ? AND LOWER(COALESCE(role,'')) = 'member' AND linkedStudentId = ? LIMIT 1");
                    $uStmt->execute([$instId, $canonicalStudentId]);
                    $memberUserId = $uStmt->fetchColumn() ?: null;
                } catch (Throwable $e) {}
                $db->prepare("INSERT INTO member_bmi_records (id, institutionId, branchId, studentId, memberName, memberUserId, measuredDate, measuredTime, measuredAt, heightCm, weightKg, bmi, heightUnit, weightUnit, rawHeight, rawWeight, waistCm, hipCm, waistHipRatio, bodyFatPct, leanMassKg, muscleMassKg, bodyWaterPct, boneMassKg, restingHeartRate, bpSystolic, bpDiastolic, source, deviceMethod, customMeasurementsJson, notes, trainerComment, trainerId, trainerName, recordedBy, updatedBy, isDeleted, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)")
                    ->execute([$id, $instId, $branchId, $canonicalStudentId, $member['name'], $memberUserId, $measuredDate, $measuredTime !== '' ? $measuredTime : null, $measuredAt, $heightCm, $weightKg, $bmi, $m['heightUnit'], $m['weightUnit'], $m['rawHeight'], $m['rawWeight'], $waistCm, $hipCm, $whr, $bodyFatPct, $leanMassKg, $muscleMassKg, $bodyWaterPct, $boneMassKg, $restingHr, $bpSys, $bpDia, $source, $deviceMethod !== '' ? $deviceMethod : null, $customMeasurements ? json_encode($customMeasurements, JSON_UNESCAPED_UNICODE) : null, $notes, $trainerComment !== '' ? $trainerComment : null, $trainerId, $trainerName, (string)($user['id'] ?? ''), (string)($user['id'] ?? ''), $now]);
            }
            $rowStmt = $db->prepare("SELECT * FROM member_bmi_records WHERE id = ?");
            $rowStmt->execute([$id]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            $row['dob'] = $member['dob'] ?? null;
            $dto = oxyfitBmiRecordDto($row, ['recordedByName' => (string)($user['name'] ?? $user['username'] ?? '')]);
            oxyfitBmiAudit($db, $row, $existingRow ? 'updated' : 'created', $user, $beforeSnapshot, $dto, oxyfitSafeText($body['changeReason'] ?? '', 500));
            logAudit('bmi', $existingRow ? 'bmi_updated' : 'bmi_recorded', 'member_bmi_record', $id, ($existingRow ? 'Updated' : 'Recorded') . " BMI measurement " . ($bmi ?? 'n/a') . " for member {$member['name']} on {$measuredDate}.", ['studentId' => $canonicalStudentId, 'bmi' => $bmi, 'measuredDate' => $measuredDate], $user, $instId, $branchId);
            jsonResponse([
                'success' => true,
                'record' => $dto,
                'updatedExisting' => (bool)$existingRow,
                'bmiDerivedFromLatestHeight' => $bmiDerivedFromLatestHeight,
                'formula' => 'BMI = Weight (kg) / Height (m)²',
                'safeguards' => oxyfitBmiSafeguards(),
                'message' => $existingRow ? 'Existing measurement for this date was updated; the previous values were preserved in the audit history.' : 'BMI measurement saved.',
            ]);
        }

        if ($method === 'PUT') {
            $user = requireAuth();
            $body = getJsonBody();
            $role = oxyfitPlatformUserRole($user);
            $id = trim((string)($body['id'] ?? ''));
            if ($id === '') jsonError('BMI record ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM member_bmi_records WHERE id = ? AND COALESCE(isDeleted,0) = 0 LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('BMI record not found.', 404);
            $instId = (string)$row['institutionId'];
            $settings = oxyfitBmiTenantSettings($db, $instId);
            if ($role === 'member' && empty($settings['allowMemberEdit'])) {
                jsonError('403 Forbidden. Editing existing BMI entries is disabled for members in this organisation.', 403);
            }
            if ($role === 'member' && ((isset($body['bpSystolic']) && $body['bpSystolic'] !== '') || (isset($body['bpDiastolic']) && $body['bpDiastolic'] !== ''))) {
                jsonError('403 Forbidden. Blood pressure can only be edited by authorised staff.', 403);
            }
            oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, (string)$row['studentId'], true);
            $errors = [];
            $date = array_key_exists('measuredDate', $body) ? trim((string)$body['measuredDate']) : (string)$row['measuredDate'];
            if (!oxyfitPtValidDate($date) || $date > date('Y-m-d')) $errors[] = 'Measurement date is invalid.';
            $time = array_key_exists('measuredTime', $body) ? trim((string)$body['measuredTime']) : (string)($row['measuredTime'] ?? '');
            if ($time !== '' && !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time)) $errors[] = 'Measurement time must be HH:MM.';
            $heightUnit = array_key_exists('heightUnit', $body) ? strtolower(trim((string)$body['heightUnit'])) : (string)($row['heightUnit'] ?? 'cm');
            $weightUnit = array_key_exists('weightUnit', $body) ? strtolower(trim((string)$body['weightUnit'])) : (string)($row['weightUnit'] ?? 'kg');
            $merged = [
                'height' => array_key_exists('height', $body) ? $body['height'] : (array_key_exists('heightCm', $body) ? $body['heightCm'] : ($row['heightUnit'] === ($heightUnit) ? ($row['heightCm'] ?? null) : ($row['rawHeight'] ?? ($row['heightCm'] ?? null)))),
                'weight' => array_key_exists('weight', $body) ? $body['weight'] : (array_key_exists('weightKg', $body) ? $body['weightKg'] : ($row['weightUnit'] === ($weightUnit) ? ($row['weightKg'] ?? null) : ($row['rawWeight'] ?? ($row['weightKg'] ?? null)))),
                'heightUnit' => $heightUnit,
                'weightUnit' => $weightUnit,
            ];
            if (!array_key_exists('height', $body) && !array_key_exists('heightCm', $body) && !array_key_exists('heightUnit', $body)) {
                $merged['height'] = $row['heightCm'] ?? null;
                $merged['heightUnit'] = 'cm';
            }
            if (!array_key_exists('weight', $body) && !array_key_exists('weightKg', $body) && !array_key_exists('weightUnit', $body)) {
                $merged['weight'] = $row['weightKg'] ?? null;
                $merged['weightUnit'] = 'kg';
            }
            $m = oxyfitBmiNormalizeMeasurements($merged, $errors);
            $heightCm = $m['heightCm']; $weightKg = $m['weightKg'];
            $waistRaw = array_key_exists('waistCm', $body) ? $body['waistCm'] : (array_key_exists('waist', $body) ? $body['waist'] : (isset($row['waistCm']) && $row['waistCm'] !== null ? (float)$row['waistCm'] : null));
            $hipRaw = array_key_exists('hipCm', $body) ? $body['hipCm'] : (array_key_exists('hip', $body) ? $body['hip'] : (isset($row['hipCm']) && $row['hipCm'] !== null ? (float)$row['hipCm'] : null));
            $waistCm = oxyfitBmiParseOptionalFloat($waistRaw, 'Waist measurement', 10, 300, $errors);
            $hipCm = oxyfitBmiParseOptionalFloat($hipRaw, 'Hip measurement', 10, 400, $errors);
            if ($waistCm !== null && array_key_exists('waist', $body) && !array_key_exists('waistCm', $body) && strtolower((string)($body['waistUnit'] ?? 'cm')) === 'in') $waistCm = round($waistCm * 2.54, 1);
            if ($hipCm !== null && array_key_exists('hip', $body) && !array_key_exists('hipCm', $body) && strtolower((string)($body['hipUnit'] ?? 'cm')) === 'in') $hipCm = round($hipCm * 2.54, 1);
            $bodyFatPct = oxyfitBmiParseOptionalFloat(array_key_exists('bodyFatPct', $body) ? $body['bodyFatPct'] : ($row['bodyFatPct'] ?? null), 'Body fat percentage', 2, 80, $errors);
            $massUnit = strtolower(trim((string)($body['massUnit'] ?? 'kg')));
            $massFactor = $massUnit === 'lb' ? 0.45359237 : 1;
            $leanMassKg = oxyfitBmiParseOptionalFloat(array_key_exists('leanMassKg', $body) ? $body['leanMassKg'] : ($row['leanMassKg'] ?? null), 'Lean mass', 0.1, 650, $errors);
            if ($leanMassKg !== null && array_key_exists('leanMassKg', $body) && $massUnit === 'lb') $leanMassKg = oxyfitBmiRound($leanMassKg * $massFactor, 2);
            $muscleMassKg = oxyfitBmiParseOptionalFloat(array_key_exists('muscleMassKg', $body) ? $body['muscleMassKg'] : ($row['muscleMassKg'] ?? null), 'Muscle mass', 0.1, 650, $errors);
            $boneMassKg = oxyfitBmiParseOptionalFloat(array_key_exists('boneMassKg', $body) ? $body['boneMassKg'] : ($row['boneMassKg'] ?? null), 'Bone mass', 0.1, 20, $errors);
            $bodyWaterPct = oxyfitBmiParseOptionalFloat(array_key_exists('bodyWaterPct', $body) ? $body['bodyWaterPct'] : ($row['bodyWaterPct'] ?? null), 'Body water percentage', 20, 80, $errors);
            $restingHr = oxyfitBmiParseOptionalInt(array_key_exists('restingHeartRate', $body) ? $body['restingHeartRate'] : ($row['restingHeartRate'] ?? null), 'Resting heart rate', 20, 250, $errors);
            $bpSys = $row['bpSystolic'] ?? null; $bpDia = $row['bpDiastolic'] ?? null;
            if ($role !== 'member') {
                $bpSys = oxyfitBmiParseOptionalInt(array_key_exists('bpSystolic', $body) ? $body['bpSystolic'] : ($row['bpSystolic'] ?? null), 'Systolic blood pressure', 50, 260, $errors);
                $bpDia = oxyfitBmiParseOptionalInt(array_key_exists('bpDiastolic', $body) ? $body['bpDiastolic'] : ($row['bpDiastolic'] ?? null), 'Diastolic blood pressure', 30, 160, $errors);
                if (($bpSys === null) !== ($bpDia === null)) $errors[] = 'Provide both systolic and diastolic blood pressure together.';
                if ($bpSys !== null && $bpDia !== null && $bpSys <= $bpDia) $errors[] = 'Systolic blood pressure must be higher than diastolic pressure.';
            }
            $customMeasurements = array_key_exists('customMeasurements', $body)
                ? oxyfitBmiParseCustomMeasurements($body['customMeasurements'], $errors)
                : (json_decode((string)($row['customMeasurementsJson'] ?? ''), true) ?: null);
            $bmi = oxyfitBmiCompute($weightKg, $heightCm);
            if ($bmi === null && array_key_exists('bmi', $body) && $body['bmi'] !== '' && is_numeric($body['bmi']) && (float)$body['bmi'] >= 5 && (float)$body['bmi'] <= 100) $bmi = round((float)$body['bmi'], 2);
            if (!empty($errors)) jsonError(implode(' ', array_unique($errors)), 400, ['fieldErrors' => array_values(array_unique($errors))]);
            if ($bmi !== null && ($bmi <= 0 || $bmi > 300)) jsonError('Implausible BMI value.', 400);
            $notes = array_key_exists('notes', $body) ? oxyfitSafeText($body['notes'], 2000) : (string)($row['notes'] ?? '');
            $trainerComment = $role !== 'member' && array_key_exists('trainerComment', $body) ? oxyfitSafeText($body['trainerComment'], 2000) : (string)($row['trainerComment'] ?? '');
            $source = array_key_exists('source', $body) ? strtolower(trim((string)$body['source'])) : (string)($row['source'] ?? 'manual');
            if (!in_array($source, ['manual', 'trainer', 'member', 'device', 'clinic', 'import'], true)) $source = (string)($row['source'] ?? 'manual');
            $deviceMethod = array_key_exists('deviceMethod', $body) ? oxyfitSafeText($body['deviceMethod'], 160) : (string)($row['deviceMethod'] ?? '');
            $whr = oxyfitBmiComputeWhr($waistCm, $hipCm);
            $measuredAt = $date . 'T' . ($time !== '' ? $time : '00:00') . ':00';
            $beforeSnapshot = oxyfitBmiRecordDto($row);
            $db->prepare("UPDATE member_bmi_records SET measuredDate = ?, measuredTime = ?, measuredAt = ?, heightCm = ?, weightKg = ?, bmi = ?, heightUnit = ?, weightUnit = ?, rawHeight = ?, rawWeight = ?, waistCm = ?, hipCm = ?, waistHipRatio = ?, bodyFatPct = ?, leanMassKg = ?, muscleMassKg = ?, bodyWaterPct = ?, boneMassKg = ?, restingHeartRate = ?, bpSystolic = ?, bpDiastolic = ?, source = ?, deviceMethod = ?, customMeasurementsJson = ?, notes = ?, trainerComment = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                ->execute([$date, $time !== '' ? $time : null, $measuredAt, $heightCm, $weightKg, $bmi, $m['heightUnit'], $m['weightUnit'], $m['rawHeight'], $m['rawWeight'], $waistCm, $hipCm, $whr, $bodyFatPct, $leanMassKg, $muscleMassKg, $bodyWaterPct, $boneMassKg, $restingHr, $bpSys, $bpDia, $source, $deviceMethod !== '' ? $deviceMethod : null, $customMeasurements ? json_encode($customMeasurements, JSON_UNESCAPED_UNICODE) : null, $notes, $trainerComment !== '' ? $trainerComment : null, (string)($user['id'] ?? ''), date('c'), $row['id']]);
            $rowStmt = $db->prepare("SELECT * FROM member_bmi_records WHERE id = ?");
            $rowStmt->execute([$row['id']]);
            $saved = $rowStmt->fetch(PDO::FETCH_ASSOC);
            $member = oxyfitBmiLoadMember($db, $instId, (string)$saved['studentId']);
            $saved['dob'] = $member['dob'] ?? null;
            $dto = oxyfitBmiRecordDto($saved, ['recordedByName' => (string)($user['name'] ?? $user['username'] ?? '')]);
            oxyfitBmiAudit($db, $saved, 'updated', $user, $beforeSnapshot, $dto, oxyfitSafeText($body['changeReason'] ?? '', 500));
            logAudit('bmi', 'bmi_updated', 'member_bmi_record', $row['id'], "BMI record updated for member {$row['studentId']} on {$date}. Previous values preserved in audit history.", ['bmi' => $bmi], $user, $instId, $row['branchId']);
            jsonResponse(['success' => true, 'record' => $dto, 'message' => 'BMI record updated. Previous values are preserved in the audit history.']);
        }

        if ($method === 'DELETE') {
            $user = requireAuth();
            $role = oxyfitPlatformUserRole($user);
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('BMI record ID is required.', 400);
            $stmt = $db->prepare("SELECT * FROM member_bmi_records WHERE id = ? AND COALESCE(isDeleted,0) = 0 LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonError('BMI record not found.', 404);
            $settings = oxyfitBmiTenantSettings($db, (string)$row['institutionId']);
            if ($role === 'member' && empty($settings['allowMemberEdit'])) {
                jsonError('403 Forbidden. Removing BMI entries is disabled for members in this organisation.', 403);
            }
            oxyfitBmiAuthorizeMemberAccess($db, $user, (string)$row['institutionId'], (string)$row['studentId'], true);
            $beforeSnapshot = oxyfitBmiRecordDto($row);
            $now = date('c');
            $db->prepare("UPDATE member_bmi_records SET isDeleted = 1, deletedAt = ?, deletedBy = ?, updatedAt = ? WHERE id = ?")
                ->execute([$now, (string)($user['id'] ?? ''), $now, $row['id']]);
            oxyfitBmiAudit($db, $row, 'archived', $user, $beforeSnapshot, null, oxyfitSafeText($_GET['reason'] ?? '', 500));
            logAudit('bmi', 'bmi_deleted', 'member_bmi_record', $row['id'], "BMI record archived for member {$row['studentId']} on {$row['measuredDate']}; data and audit retained.", ['studentId' => $row['studentId']], $user, (string)$row['institutionId'], $row['branchId']);
            jsonResponse(['success' => true, 'message' => 'BMI record archived. Historical data and audit trail were preserved.']);
        }
    }

    if (($path === '/bmi/export' || $path === '/bmi/print') && $method === 'GET') {
        $user = requireAuth();
        $role = oxyfitPlatformUserRole($user);
        $instId = isRootUser($user) ? (trim((string)($_GET['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        $settings = oxyfitBmiTenantSettings($db, $instId);
        $memberId = trim((string)($_GET['studentId'] ?? ($_GET['memberId'] ?? '')));
        if ($role === 'member') {
            $ids = oxyfitPtMemberIdentifiers($db, $user);
            if ($memberId === '') $memberId = $ids[0] ?? '';
            if ($memberId === '' || !in_array($memberId, $ids, true)) jsonError('403 Forbidden. You can only export your own BMI data.', 403);
        } elseif (!(oxyfitBmiCanManage($user) || in_array($role, ['staff'], true) || hasPermission($user, 'bmi', 'export'))) {
            jsonError('403 Forbidden. BMI export is restricted to authorised staff.', 403);
        }
        if ($memberId !== '') oxyfitBmiAuthorizeMemberAccess($db, $user, $instId, $memberId, false);
        $member = $memberId !== '' ? oxyfitBmiLoadMember($db, $instId, $memberId) : null;
        $canonicalId = $member ? (string)($member['studentId'] ?: $member['id']) : $memberId;
        $where = ['institutionId = ?', 'COALESCE(isDeleted,0) = 0'];
        $params = [$instId];
        if ($canonicalId !== '') { $where[] = '(studentId = ? OR studentId = ?)'; $params[] = $canonicalId; $params[] = $member ? (string)$member['id'] : $canonicalId; }
        if ($role === 'staff') { $where[] = 'trainerId = ?'; $params[] = (string)$user['id']; }
        if (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['from'])) { $where[] = 'measuredDate >= ?'; $params[] = (string)$_GET['from']; }
        if (!empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['to'])) { $where[] = 'measuredDate <= ?'; $params[] = (string)$_GET['to']; }
        $stmt = $db->prepare("SELECT * FROM member_bmi_records WHERE " . implode(' AND ', $where) . " ORDER BY measuredDate ASC, COALESCE(measuredTime,'00:00') ASC LIMIT 5000");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $recorderNames = oxyfitBmiResolveRecorderNames($db, $rows);
        logAudit('bmi', $path === '/bmi/print' ? 'bmi_print_viewed' : 'bmi_exported', 'member_bmi_record', $canonicalId ?: 'bulk', ($path === '/bmi/print' ? 'Viewed printable history of ' : 'Exported ') . count($rows) . ' BMI records.', ['count' => count($rows)], $user, $instId, null);
        if ($path === '/bmi/print') {
            $memberLabel = $member['name'] ?? 'All members';
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            $e = static fn($v) => htmlspecialchars(is_scalar($v) ? (string)$v : '', ENT_QUOTES, 'UTF-8');
            $safeguards = oxyfitBmiSafeguards();
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>BMI History — ' . $e($memberLabel) . '</title><style>body{font-family:system-ui,-apple-system,sans-serif;color:#0f172b;margin:24px;font-size:12px}h1{font-size:20px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:16px}th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:left;vertical-align:top}th{background:#f1f5f9}.caveat{margin-top:16px;padding:12px;border:1px solid #cbd5e1;border-radius:8px;color:#475569}.print-btn{margin:12px 0;padding:8px 14px;border:0;border-radius:8px;background:#DA092D;color:#fff;font-weight:600;cursor:pointer}@media print{.print-btn{display:none}body{margin:0}}</style></head><body>';
            echo '<button class="print-btn" onclick="window.print()">Print / Save as PDF</button>';
            echo '<h1>Lifetime BMI &amp; Body Composition History</h1><p>Member: <strong>' . $e($memberLabel) . '</strong> · Generated ' . $e(date('Y-m-d H:i')) . '</p>';
            echo '<table><thead><tr><th>Date / time</th><th>Height (cm)</th><th>Weight (kg)</th><th>BMI</th><th>Screening</th><th>Waist (cm)</th><th>Hip (cm)</th><th>WHR</th><th>Body fat %</th><th>Lean mass (kg)</th><th>Muscle (kg)</th><th>Water %</th><th>Bone (kg)</th><th>RHR</th><th>BP</th><th>Source / device</th><th>Recorded by</th><th>Notes</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $rec = oxyfitBmiRecordDto(array_merge($r, ['dob' => $member['dob'] ?? null]), ['forMember' => $role === 'member', 'showTrainerComments' => !empty($settings['showTrainerComments']), 'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers']), 'recordedByName' => $recorderNames[(string)($r['recordedBy'] ?? '')] ?? null]);
                echo '<tr><td>' . $e($rec['measuredDate'] . ' ' . ($rec['measuredTime'] ?? '')) . '</td><td>' . $e($rec['heightCm'] ?? '—') . '</td><td>' . $e($rec['weightKg'] ?? '—') . '</td><td>' . $e($rec['bmi'] ?? '—') . '</td><td>' . $e($rec['classification']['category'] ?? '') . '</td><td>' . $e($rec['waistCm'] ?? '—') . '</td><td>' . $e($rec['hipCm'] ?? '—') . '</td><td>' . $e($rec['waistHipRatio'] ?? '—') . '</td><td>' . $e($rec['bodyFatPct'] ?? '—') . '</td><td>' . $e($rec['derivedLeanMassKg'] ?? '—') . '</td><td>' . $e($rec['muscleMassKg'] ?? '—') . '</td><td>' . $e($rec['bodyWaterPct'] ?? '—') . '</td><td>' . $e($rec['boneMassKg'] ?? '—') . '</td><td>' . $e($rec['restingHeartRate'] ?? '—') . '</td><td>' . $e(($rec['bpSystolic'] && $rec['bpDiastolic']) ? $rec['bpSystolic'] . '/' . $rec['bpDiastolic'] : '—') . '</td><td>' . $e(trim(($rec['source'] ?? '') . ' ' . ($rec['deviceMethod'] ?? ''))) . '</td><td>' . $e($rec['recordedByName'] ?? $rec['recordedBy'] ?? '—') . '</td><td>' . $e($rec['notes'] ?? '') . '</td></tr>';
            }
            echo '</tbody></table><div class="caveat"><strong>Health note:</strong> ' . $e($safeguards['statement']) . ' ' . $e($safeguards['ageGuidance']) . '</div>';
            echo '</body></html>';
            exit;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="bmi-records-' . date('Ymd-His') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map('sanitizeCsvCell', ['Record ID', 'Member ID', 'Measured Date', 'Measured Time', 'Height (cm)', 'Weight (kg)', 'BMI', 'Category', 'Waist (cm)', 'Hip (cm)', 'Waist-to-Hip Ratio', 'Body Fat %', 'Lean Mass (kg)', 'Muscle Mass (kg)', 'Body Water %', 'Bone Mass (kg)', 'Resting Heart Rate', 'BP Systolic', 'BP Diastolic', 'Source', 'Device/Method', 'Custom Measurements', 'Trainer', 'Trainer Comment', 'Recorded By', 'Notes']));
        foreach ($rows as $r) {
            $rec = oxyfitBmiRecordDto(array_merge($r, ['dob' => $member['dob'] ?? null]), ['forMember' => $role === 'member', 'showTrainerComments' => !empty($settings['showTrainerComments']), 'showBloodPressureToMembers' => !empty($settings['showBloodPressureToMembers']), 'recordedByName' => $recorderNames[(string)($r['recordedBy'] ?? '')] ?? null]);
            $customStr = '';
            if (!empty($rec['customMeasurements'])) {
                $parts = [];
                foreach ($rec['customMeasurements'] as $cm) $parts[] = ($cm['label'] ?? '') . ': ' . ($cm['value'] ?? '') . (!empty($cm['unit']) ? ' ' . $cm['unit'] : '');
                $customStr = implode('; ', $parts);
            }
            fputcsv($out, array_map('sanitizeCsvCell', [
                $rec['id'], $rec['studentId'], $rec['measuredDate'], $rec['measuredTime'] ?? '', $rec['heightCm'] ?? '', $rec['weightKg'] ?? '', $rec['bmi'] ?? '',
                $rec['classification']['category'] ?? '', $rec['waistCm'] ?? '', $rec['hipCm'] ?? '', $rec['waistHipRatio'] ?? '',
                $rec['bodyFatPct'] ?? '', $rec['derivedLeanMassKg'] ?? '', $rec['muscleMassKg'] ?? '', $rec['bodyWaterPct'] ?? '', $rec['boneMassKg'] ?? '',
                $rec['restingHeartRate'] ?? '', $rec['bpSystolic'] ?? '', $rec['bpDiastolic'] ?? '', $rec['source'] ?? '', $rec['deviceMethod'] ?? '',
                $customStr, $rec['trainerName'] ?? '', $rec['trainerComment'] ?? '', $rec['recordedByName'] ?? ($rec['recordedBy'] ?? ''), $rec['notes'] ?? '',
            ]));
        }
        fclose($out);
        exit;
    }
}

// ---------------------------------------------------------------------------
// ROOT platform pricing configuration (global control)
// ---------------------------------------------------------------------------
function oxyfitHandlePlatformSettingsRoutes(PDO $db, string $path, string $method): void {
    if ($path === '/root/pricing' || $path === '/root/pricing/history') {
        $user = requireAuth();
        if (!oxyfitCanManagePlatformPricing($user)) {
            logAudit('pricing', 'permission_denied', 'config', 'platformPricingConfig', "Denied platform pricing access for {$user['username']} ({$user['role']}).", [], $user);
            jsonError('403 Forbidden. Subscription pricing requires Administrator or authorised pricing-manager access.', 403);
        }
        if ($path === '/root/pricing/history' && $method === 'GET') {
            $history = oxyfitGetPricingHistory($db);
            $list = [];
            foreach ($history as $h) {
                if (!is_array($h)) continue;
                $list[] = [
                    'version' => (int)($h['version'] ?? 0), 'savedAt' => $h['savedAt'] ?? null,
                    'savedBy' => $h['savedBy'] ?? null, 'configured' => !empty($h['configured']),
                    'checkoutEnabled' => !empty($h['checkoutEnabled']), 'active' => $h['active'] ?? true,
                    'currency' => $h['currency'] ?? 'INR', 'planCount' => (int)($h['planCount'] ?? 0),
                    'summary' => $h['summary'] ?? '',
                    'config' => $h['config'] ?? null,
                ];
            }
            jsonResponse(['success' => true, 'history' => $list, 'total' => count($list)]);
        }
        if ($path !== '/root/pricing') jsonError('Endpoint not found.', 404);
        if ($method === 'GET') {
            $cfg = oxyfitGetPricingConfig($db);
            jsonResponse(['success' => true, 'pricing' => $cfg, 'public' => oxyfitPublicPricingPayload($cfg), 'historyCount' => count(oxyfitGetPricingHistory($db))]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $body = getJsonBody();
            // Preserve previously saved catalogue/package/manager settings when a caller sends
            // a partial update (fields omitted from the payload keep their saved values).
            $current = oxyfitGetPricingConfig($db);
            $preserveKeys = [
                'currency', 'currencySymbol', 'baseSubscription', 'branchAddOnRate', 'taxRate', 'taxLabel',
                'taxNote', 'billingNote', 'notes', 'billingCycles', 'defaultCycle', 'planName', 'planSummary',
                'plans', 'inclusions', 'addons', 'addonCatalog', 'discounts', 'branchPackages',
                'pricingManagers', 'checkoutEnabled', 'active', 'trialDays', 'effectiveFrom',
            ];
            foreach ($preserveKeys as $pk) {
                if (!array_key_exists($pk, $body) && array_key_exists($pk, $current)) {
                    $body[$pk] = $current[$pk];
                }
            }
            $errors = [];
            $cfg = oxyfitNormalizePricingConfig($body, $errors);
            if (!empty($errors)) {
                jsonError(implode(' ', array_unique($errors)), 400, ['fieldErrors' => array_values(array_unique($errors))]);
            }
            $cfg = oxyfitSavePricingConfig($db, $cfg, $user);
            logAudit('pricing', 'pricing_config_updated', 'config', 'platformPricingConfig', 'Platform subscription pricing configuration updated.', ['version' => $cfg['version'], 'configured' => $cfg['configured'], 'checkoutEnabled' => $cfg['checkoutEnabled'], 'active' => $cfg['active'], 'currency' => $cfg['currency'], 'baseSubscription' => $cfg['baseSubscription'], 'branchAddOnRate' => $cfg['branchAddOnRate'], 'taxRate' => $cfg['taxRate'], 'plans' => count($cfg['plans'] ?? []), 'branchPackages' => count($cfg['branchPackages'] ?? []), 'pricingManagers' => count($cfg['pricingManagers'] ?? [])], $user);
            jsonResponse(['success' => true, 'pricing' => $cfg, 'public' => oxyfitPublicPricingPayload($cfg), 'message' => $cfg['configured'] ? 'Pricing configuration saved.' : 'Draft saved. Configure base subscription and branch add-on rate to enable checkout.']);
        }
    }
}

// ---------------------------------------------------------------------------
// Tenant subscription management (permitted tenant managers + internal platform admin)
// Subscription price snapshots are immutable; status/notes changes are recorded in history.
// ---------------------------------------------------------------------------
function oxyfitSubscriptionActorCanManage(array $user, string $instId): bool {
    if (isRootUser($user)) return true;
    if ((string)($user['institutionId'] ?? 'inst_default') !== $instId) return false;
    $role = oxyfitPlatformUserRole($user);
    if (in_array($role, ['admin', 'global_manager'], true)) return true;
    return hasPermission($user, 'subscriptions', 'manage') || hasPermission($user, 'settings', 'manage');
}

function oxyfitHandleTenantSubscriptionRoutes(PDO $db, string $path, string $method): void {
    $user = requireAuth();
    $role = oxyfitPlatformUserRole($user);
    if ($path === '/subscriptions' && $method === 'GET') {
        $instId = isRootUser($user) ? trim((string)($_GET['institutionId'] ?? '')) : (string)($user['institutionId'] ?? 'inst_default');
        if (!isRootUser($user) && !oxyfitSubscriptionActorCanManage($user, $instId)) {
            jsonError('403 Forbidden. Subscription access requires billing management permission.', 403);
        }
        $where = [];
        $params = [];
        if ($instId !== '') { $where[] = 'institutionId = ?'; $params[] = $instId; }
        if (!empty($_GET['status'])) { $where[] = 'status = ?'; $params[] = strtolower(trim((string)$_GET['status'])); }
        $sql = "SELECT * FROM tenant_subscriptions" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY createdAt DESC LIMIT 500";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            if (!isRootUser($user) && (string)$r['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) continue;
            if (!oxyfitPlatformCanAccessBranch($user, (string)$r['institutionId'], null)) continue;
            $out[] = oxyfitSubscriptionDto($r);
        }
        jsonResponse(['success' => true, 'subscriptions' => $out, 'total' => count($out)]);
    }
    if ($path === '/subscriptions' && $method === 'POST') {
        $body = getJsonBody();
        $instId = isRootUser($user) ? (trim((string)($body['institutionId'] ?? '')) ?: oxyfitDefaultInstitutionId()) : (string)($user['institutionId'] ?? 'inst_default');
        if (!oxyfitSubscriptionActorCanManage($user, $instId)) jsonError('403 Forbidden. You cannot manage subscriptions for this organisation.', 403);
        $instChk = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
        $instChk->execute([$instId]);
        if (!$instChk->fetchColumn()) jsonError('Organisation not found.', 404);
        $branches = isset($body['branches']) && $body['branches'] !== '' ? (int)$body['branches'] : 1;
        if ($branches < 1 || $branches > 500) jsonError('Branches must be between 1 and 500.', 400);
        $planId = trim((string)($body['planId'] ?? ($body['plan'] ?? '')));
        $cycle = strtolower(trim((string)($body['billingCycle'] ?? ($body['cycle'] ?? ''))));
        $addons = is_array($body['addons'] ?? null) ? $body['addons'] : [];
        $discountCode = trim((string)($body['discountCode'] ?? ''));
        $cfg = oxyfitGetPricingConfig($db);
        $packageId = trim((string)($body['packageId'] ?? ($body['package'] ?? '')));
        $quoteRes = oxyfitComputePricingQuote($cfg, $branches, $cycle, ['planId' => $planId, 'packageId' => $packageId, 'addons' => $addons, 'discountCode' => $discountCode]);
        if (empty($quoteRes['success'])) jsonError($quoteRes['error'] ?? 'Unable to compute subscription pricing.', 400);
        $q = $quoteRes['quote'];
        // Ignore any client-supplied price/total fields by design; snapshot only server-computed values.
        $status = strtolower(trim((string)($body['status'] ?? 'active')));
        if (!in_array($status, ['trialing', 'active', 'past_due', 'cancelled'], true)) $status = 'active';
        $trialDays = (int)($q['trialDays'] ?? 0);
        if ($status === 'active' && $trialDays > 0 && filter_var($body['startTrial'] ?? false, FILTER_VALIDATE_BOOLEAN) === true) $status = 'trialing';
        $now = date('c');
        $startsAt = trim((string)($body['startsAt'] ?? ''));
        if ($startsAt !== '') {
            $sd = DateTime::createFromFormat('Y-m-d', $startsAt);
            if (!$sd || $sd->format('Y-m-d') !== $startsAt) jsonError('Start date must be YYYY-MM-DD.', 400);
        } else {
            $startsAt = gmdate('Y-m-d');
        }
        $periodEnd = (new DateTimeImmutable($startsAt, new DateTimeZone('UTC')))->modify('+' . max(1, (int)$q['billingMonths']) . ' months');
        if ($status === 'trialing' && $trialDays > 0) $periodEnd = (new DateTimeImmutable($startsAt, new DateTimeZone('UTC')))->modify('+' . $trialDays . ' days');
        $id = generateUuid('sub');
        $snapshot = [
            'id' => $id, 'institutionId' => $instId,
            'planId' => (string)($q['planId'] ?? 'default'), 'planName' => (string)($q['planName'] ?? ''),
            'billingCycle' => (string)$q['billingCycle'], 'billingMonths' => (int)$q['billingMonths'],
            'branches' => (int)$q['branches'], 'includedBranches' => (int)$q['includedBranches'],
            'basePrice' => (float)$q['baseSubscription'], 'branchAddOnRate' => (float)$q['branchAddOnRate'],
            'branchAddOns' => (float)$q['branchAddOns'], 'addonTotal' => (float)($q['addonTotal'] ?? 0),
            'addonLinesJson' => json_encode($q['addonLines'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'discountPct' => (float)$q['discountPct'], 'discountCode' => $q['discountCode']['code'] ?? null,
            'discountAmount' => (float)$q['discountAmount'], 'subtotal' => (float)$q['subtotal'],
            'taxRate' => (float)$q['taxRate'], 'taxAmount' => (float)$q['taxAmount'], 'total' => (float)$q['total'],
            'currency' => (string)$q['currency'], 'trialDays' => $trialDays,
            'pricingVersion' => (int)($cfg['version'] ?? 1),
            'status' => $status, 'startsAt' => $startsAt, 'currentPeriodEnd' => $periodEnd->format('Y-m-d'),
            'notes' => oxyfitSafeText($body['notes'] ?? '', 1000),
            'createdBy' => (string)($user['id'] ?? ''), 'createdAt' => $now, 'updatedAt' => $now,
        ];
        $db->prepare("INSERT INTO tenant_subscriptions (id, institutionId, planId, planName, billingCycle, billingMonths, branches, includedBranches, basePrice, branchAddOnRate, branchAddOns, addonTotal, addonLinesJson, discountPct, discountCode, discountAmount, subtotal, taxRate, taxAmount, total, currency, trialDays, pricingVersion, status, startsAt, currentPeriodEnd, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$snapshot['id'], $snapshot['institutionId'], $snapshot['planId'], $snapshot['planName'], $snapshot['billingCycle'], $snapshot['billingMonths'], $snapshot['branches'], $snapshot['includedBranches'], $snapshot['basePrice'], $snapshot['branchAddOnRate'], $snapshot['branchAddOns'], $snapshot['addonTotal'], $snapshot['addonLinesJson'], $snapshot['discountPct'], $snapshot['discountCode'], $snapshot['discountAmount'], $snapshot['subtotal'], $snapshot['taxRate'], $snapshot['taxAmount'], $snapshot['total'], $snapshot['currency'], $snapshot['trialDays'], $snapshot['pricingVersion'], $snapshot['status'], $snapshot['startsAt'], $snapshot['currentPeriodEnd'], $snapshot['notes'], $snapshot['createdBy'], $snapshot['createdAt'], $snapshot['updatedAt']]);
        $db->prepare("INSERT INTO tenant_subscription_history (id, subscriptionId, institutionId, action, summary, snapshotJson, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, 'created', ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('subh'), $id, $instId, 'Subscription created', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? ''), $role, $now]);
        logAudit('subscriptions', 'subscription_created', 'tenant_subscription', $id, "Subscription created for {$instId} ({$snapshot['planName']}).", ['total' => $snapshot['total'], 'currency' => $snapshot['currency']], $user, $instId, null);
        $rowStmt = $db->prepare("SELECT * FROM tenant_subscriptions WHERE id = ?");
        $rowStmt->execute([$id]);
        jsonResponse(['success' => true, 'subscription' => oxyfitSubscriptionDto($rowStmt->fetch(PDO::FETCH_ASSOC)), 'message' => 'Subscription created.'], 201);
    }
    if ($path === '/subscriptions' && in_array($method, ['PUT', 'PATCH'], true)) {
        $body = getJsonBody();
        $id = trim((string)($body['id'] ?? ''));
        if ($id === '') jsonError('Subscription ID is required.', 400);
        $stmt = $db->prepare("SELECT * FROM tenant_subscriptions WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('Subscription not found.', 404);
        if (!oxyfitSubscriptionActorCanManage($user, (string)$row['institutionId'])) jsonError('403 Forbidden. You cannot manage this subscription.', 403);
        if (!oxyfitPlatformCanAccessBranch($user, (string)$row['institutionId'], null)) jsonError('403 Forbidden. Branch access denied.', 403);
        $changed = [];
        $updates = [];
        $params = [];
        if (array_key_exists('status', $body)) {
            $newStatus = strtolower(trim((string)$body['status']));
            if (!in_array($newStatus, ['trialing', 'active', 'past_due', 'cancelled'], true)) jsonError('Invalid subscription status.', 400);
            if ($newStatus !== (string)$row['status']) { $updates[] = 'status = ?'; $params[] = $newStatus; $changed['status'] = ['from' => $row['status'], 'to' => $newStatus]; }
        }
        if (array_key_exists('currentPeriodEnd', $body)) {
            $cpe = trim((string)$body['currentPeriodEnd']);
            $cd = DateTime::createFromFormat('Y-m-d', $cpe);
            if (!$cd || $cd->format('Y-m-d') !== $cpe) jsonError('Current period end must be YYYY-MM-DD.', 400);
            if ($cpe !== (string)$row['currentPeriodEnd']) { $updates[] = 'currentPeriodEnd = ?'; $params[] = $cpe; $changed['currentPeriodEnd'] = ['from' => $row['currentPeriodEnd'], 'to' => $cpe]; }
        }
        if (array_key_exists('notes', $body)) {
            $notes = oxyfitSafeText($body['notes'], 1000);
            if ($notes !== (string)($row['notes'] ?? '')) { $updates[] = 'notes = ?'; $params[] = $notes; $changed['notes'] = ['from' => $row['notes'] ?? '', 'to' => $notes]; }
        }
        // Authorised manual adjustment (ROOT or tenant admin only) is additive and recorded; base snapshot remains unchanged.
        if (!empty($body['adjustment'])) {
            $adj = is_array($body['adjustment']) ? $body['adjustment'] : [];
            if (!isRootUser($user) && !isTenantAdmin($user)) jsonError('403 Forbidden. Only platform administration or a tenant administrator may post a billing adjustment.', 403);
            $delta = isset($adj['amount']) && is_numeric($adj['amount']) ? round((float)$adj['amount'], 2) : null;
            $reason = oxyfitSafeText($adj['reason'] ?? '', 500);
            if ($delta === null || abs($delta) > 100000000 || $reason === '') jsonError('Adjustment requires a numeric amount and a reason.', 400);
            $updates[] = 'adjustmentTotal = COALESCE(adjustmentTotal, 0) + ?'; $params[] = $delta;
            $updates[] = 'adjustmentReason = ?'; $params[] = $reason;
            $changed['adjustment'] = ['amount' => $delta, 'reason' => $reason];
        }
        if (empty($updates)) jsonError('No permitted subscription changes supplied.', 400);
        $now = date('c');
        $updates[] = 'updatedAt = ?'; $params[] = $now; $params[] = $row['id'];
        $db->prepare("UPDATE tenant_subscriptions SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
        $afterStmt = $db->prepare("SELECT * FROM tenant_subscriptions WHERE id = ?");
        $afterStmt->execute([$row['id']]);
        $after = $afterStmt->fetch(PDO::FETCH_ASSOC);
        $db->prepare("INSERT INTO tenant_subscription_history (id, subscriptionId, institutionId, action, summary, snapshotJson, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, 'updated', ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('subh'), $row['id'], $row['institutionId'], 'Subscription updated: ' . implode(', ', array_keys($changed)), json_encode(['changes' => $changed, 'after' => oxyfitSubscriptionDto($after)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $user['id'] ?? '', $user['name'] ?? ($user['username'] ?? ''), $role, $now]);
        logAudit('subscriptions', 'subscription_updated', 'tenant_subscription', $row['id'], "Subscription updated for {$row['institutionId']}.", $changed, $user, (string)$row['institutionId'], null);
        jsonResponse(['success' => true, 'subscription' => oxyfitSubscriptionDto($after), 'message' => 'Subscription updated.']);
    }
    if ($path === '/subscriptions/history' && $method === 'GET') {
        $id = trim((string)($_GET['id'] ?? ($_GET['subscriptionId'] ?? '')));
        if ($id === '') jsonError('Subscription ID is required.', 400);
        $stmt = $db->prepare("SELECT * FROM tenant_subscriptions WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('Subscription not found.', 404);
        if (!isRootUser($user) && (string)$row['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant subscription access denied.', 403);
        }
        if (!oxyfitSubscriptionActorCanManage($user, (string)$row['institutionId'])) {
            jsonError('403 Forbidden. Subscription history requires billing management permission.', 403);
        }
        if (!oxyfitPlatformCanAccessBranch($user, (string)$row['institutionId'], null)) jsonError('403 Forbidden. Branch access denied.', 403);
        $hStmt = $db->prepare("SELECT * FROM tenant_subscription_history WHERE subscriptionId = ? ORDER BY createdAt DESC, id DESC LIMIT 200");
        $hStmt->execute([$row['id']]);
        $history = [];
        foreach ($hStmt->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $history[] = [
                'id' => $h['id'], 'action' => $h['action'], 'summary' => $h['summary'],
                'snapshot' => json_decode((string)$h['snapshotJson'], true) ?: [],
                'actorName' => $h['actorName'], 'actorRole' => $h['actorRole'], 'createdAt' => $h['createdAt'],
            ];
        }
        jsonResponse(['success' => true, 'subscription' => oxyfitSubscriptionDto($row), 'history' => $history]);
    }
}

function oxyfitSubscriptionDto(array $row): array {
    $out = [
        'id' => $row['id'], 'institutionId' => $row['institutionId'],
        'planId' => $row['planId'] ?? '', 'planName' => $row['planName'] ?? '',
        'billingCycle' => $row['billingCycle'] ?? '', 'billingMonths' => (int)($row['billingMonths'] ?? 1),
        'branches' => (int)($row['branches'] ?? 1), 'includedBranches' => (int)($row['includedBranches'] ?? 1),
        'basePrice' => (float)($row['basePrice'] ?? 0), 'branchAddOnRate' => (float)($row['branchAddOnRate'] ?? 0),
        'branchAddOns' => (float)($row['branchAddOns'] ?? 0),
        'addonTotal' => (float)($row['addonTotal'] ?? 0),
        'addonLines' => json_decode((string)($row['addonLinesJson'] ?? ''), true) ?: [],
        'discountPct' => (float)($row['discountPct'] ?? 0), 'discountCode' => $row['discountCode'] ?? null,
        'discountAmount' => (float)($row['discountAmount'] ?? 0), 'subtotal' => (float)($row['subtotal'] ?? 0),
        'taxRate' => (float)($row['taxRate'] ?? 0), 'taxAmount' => (float)($row['taxAmount'] ?? 0),
        'total' => (float)($row['total'] ?? 0),
        'adjustmentTotal' => (float)($row['adjustmentTotal'] ?? 0), 'adjustmentReason' => $row['adjustmentReason'] ?? null,
        'currency' => $row['currency'] ?? 'INR', 'trialDays' => (int)($row['trialDays'] ?? 0),
        'pricingVersion' => (int)($row['pricingVersion'] ?? 1),
        'status' => $row['status'] ?? 'active', 'startsAt' => $row['startsAt'] ?? null,
        'currentPeriodEnd' => $row['currentPeriodEnd'] ?? null, 'notes' => $row['notes'] ?? '',
        'createdBy' => $row['createdBy'] ?? '', 'createdAt' => $row['createdAt'] ?? '', 'updatedAt' => $row['updatedAt'] ?? '',
    ];
    return $out;
}

function handlePlatformModuleRoutes(string $path, string $method): void {
    $db = getDB();
    if (!$db) return;
    if ($path === '/public/pricing' || $path === '/public/pricing/quote') {
        oxyfitHandlePublicPricingRoutes($db, $path, $method);
        return;
    }
    if ($path === '/public/forms' || $path === '/public/forms/submit' || strpos($path, '/forms') === 0) {
        oxyfitHandleFormsRoutes($db, $path, $method);
        return;
    }
    if (strpos($path, '/pt/') === 0) {
        oxyfitHandlePtRoutes($db, $path, $method);
        return;
    }
    if (strpos($path, '/bmi/') === 0) {
        oxyfitHandleBmiRoutes($db, $path, $method);
        return;
    }
    if ($path === '/root/pricing' || $path === '/root/pricing/history') {
        oxyfitHandlePlatformSettingsRoutes($db, $path, $method);
        return;
    }
    if (strpos($path, '/subscriptions') === 0) {
        oxyfitHandleTenantSubscriptionRoutes($db, $path, $method);
        return;
    }
}

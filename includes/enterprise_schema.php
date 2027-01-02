<?php
/**
 * OxyFit Enterprise schema migrations (additive, idempotent, SQLite + MySQL/MariaDB).
 *
 * Every table/column introduced here is additive: existing accounts, sessions,
 * invoices, payroll records and audit rows are never deleted or rewritten.
 * Called from runDatabaseMigrations() (which is also invoked by the safe deployment
 * engine baseline migration), so fresh installs and upgrades converge on the same schema.
 */

function oxyfitEnterpriseTableDdl(string $driver): array {
    $mysql = $driver === 'mysql';
    $pk = $mysql ? 'VARCHAR(80) NOT NULL PRIMARY KEY' : 'TEXT PRIMARY KEY';
    $v = static function (int $len = 80) use ($mysql): string {
        return $mysql ? "VARCHAR({$len})" : 'TEXT';
    };
    $txt = $mysql ? 'LONGTEXT' : 'TEXT';
    $int = $mysql ? 'INT' : 'INTEGER';
    $dec = $mysql ? 'DECIMAL(14,2)' : 'REAL';
    $coord = $mysql ? 'DECIMAL(10,7)' : 'REAL';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $tables = [];

    // ---- CRM ownership, teams, follow-ups, automation, saved views ----
    $tables['crm_teams'] = "CREATE TABLE IF NOT EXISTS crm_teams (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', name {$v(160)} NOT NULL, code {$v(60)} NULL, managerUserId {$v()} NULL, status {$v(30)} NOT NULL DEFAULT 'active', createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_team_members'] = "CREATE TABLE IF NOT EXISTS crm_team_members (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', teamId {$v()} NOT NULL, userId {$v()} NOT NULL, roleInTeam {$v(40)} DEFAULT 'member', status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_lead_ownership'] = "CREATE TABLE IF NOT EXISTS crm_lead_ownership (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', enquiryId {$v()} NOT NULL, originalOwnerId {$v()} NULL, originalOwnerName {$v(160)} NULL, originalOwnerAt {$v(40)} NULL, currentOwnerId {$v()} NULL, currentOwnerName {$v(160)} NULL, currentResponsibleId {$v()} NULL, temporaryAssigneeId {$v()} NULL, actualFollowerId {$v()} NULL, actualCloserId {$v()} NULL, teamId {$v()} NULL, handoverType {$v(40)} DEFAULT 'permanent', startDate {$v(40)} NULL, endDate {$v(40)} NULL, returnToOwnerId {$v()} NULL, autoReturnAt {$v(40)} NULL, reason TEXT NULL, approvalStatus {$v(30)} DEFAULT 'approved', approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, isActive {$int} DEFAULT 1, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_handovers'] = "CREATE TABLE IF NOT EXISTS crm_handovers (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', enquiryId {$v()} NOT NULL, fromOwnerId {$v()} NULL, fromOwnerName {$v(160)} NULL, toOwnerId {$v()} NULL, toOwnerName {$v(160)} NULL, temporaryAssigneeId {$v()} NULL, handoverType {$v(40)} NOT NULL DEFAULT 'permanent', startDate {$v(40)} NULL, endDate {$v(40)} NULL, autoReturnAt {$v(40)} NULL, returnToOwnerId {$v()} NULL, reason TEXT NULL, approvalStatus {$v(30)} DEFAULT 'approved', approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'active', createdBy {$v()} NULL, createdAt {$v(40)} NULL, endedAt {$v(40)} NULL, endedReason TEXT NULL){$suffix}";
    $tables['crm_followups'] = "CREATE TABLE IF NOT EXISTS crm_followups (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', enquiryId {$v()} NOT NULL, ownerUserId {$v()} NULL, ownerName {$v(160)} NULL, assignedTo {$v()} NULL, assignedName {$v(160)} NULL, dueAt {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'pending', priority {$v(30)} DEFAULT 'normal', channel {$v(30)} DEFAULT 'call', notes TEXT NULL, outcome TEXT NULL, completedAt {$v(40)} NULL, completedBy {$v()} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_attachments'] = "CREATE TABLE IF NOT EXISTS crm_attachments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', entityType {$v(40)} DEFAULT 'enquiry', entityId {$v()} NOT NULL, fileName {$v(200)} NOT NULL, mimeType {$v(120)} NULL, sizeBytes {$int} DEFAULT 0, contentData {$txt} NULL, storageRef {$v(200)} NULL, uploadedBy {$v()} NULL, uploadedByName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_automation_rules'] = "CREATE TABLE IF NOT EXISTS crm_automation_rules (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'all', name {$v(180)} NOT NULL, description TEXT NULL, triggerEvent {$v(60)} NOT NULL, conditionsJson {$txt} NULL, actionsJson {$txt} NULL, isActive {$int} NOT NULL DEFAULT 1, executionCount {$int} DEFAULT 0, lastRunAt {$v(40)} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_automation_runs'] = "CREATE TABLE IF NOT EXISTS crm_automation_runs (id {$pk}, ruleId {$v()} NOT NULL, institutionId {$v()} NOT NULL DEFAULT 'inst_default', entityType {$v(40)} NULL, entityId {$v()} NULL, actionKey {$v(160)} NOT NULL, status {$v(30)} NOT NULL DEFAULT 'executed', detailsJson {$txt} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_saved_views'] = "CREATE TABLE IF NOT EXISTS crm_saved_views (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, name {$v(160)} NOT NULL, filtersJson {$txt} NULL, isShared {$int} DEFAULT 0, createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_custom_fields'] = "CREATE TABLE IF NOT EXISTS crm_custom_fields (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', entityType {$v(40)} DEFAULT 'enquiry', fieldKey {$v(80)} NOT NULL, label {$v(160)} NOT NULL, fieldType {$v(30)} DEFAULT 'text', optionsJson {$txt} NULL, isRequired {$int} DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_pipelines'] = "CREATE TABLE IF NOT EXISTS crm_pipelines (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', pipelineKey {$v(60)} NOT NULL DEFAULT 'default', name {$v(160)} NOT NULL, isDefault {$int} DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_pipeline_stages'] = "CREATE TABLE IF NOT EXISTS crm_pipeline_stages (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', pipelineKey {$v(60)} NOT NULL DEFAULT 'default', stageKey {$v(60)} NOT NULL, label {$v(80)} NOT NULL, color {$v(10)} DEFAULT '#64748B', stageType {$v(20)} NOT NULL DEFAULT 'open', probability {$int} DEFAULT 0, sortOrder {$int} DEFAULT 0, isActive {$int} NOT NULL DEFAULT 1, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_lead_code_sequences'] = "CREATE TABLE IF NOT EXISTS crm_lead_code_sequences (id {$pk}, nextNumber {$int} NOT NULL DEFAULT 1, updatedAt {$v(40)} NULL){$suffix}";
    $tables['crm_conversions'] = "CREATE TABLE IF NOT EXISTS crm_conversions (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', enquiryId {$v()} NOT NULL, teamId {$v()} NULL, originalOwnerId {$v()} NULL, originalOwnerName {$v(160)} NULL, closerId {$v()} NULL, closerName {$v(160)} NULL, contributorsJson {$txt} NULL, conversionValue {$dec} DEFAULT 0, commissionPolicyJson {$txt} NULL, commissionJson {$txt} NULL, commissionTotal {$dec} DEFAULT 0, status {$v(20)} NOT NULL DEFAULT 'active', convertedBy {$v()} NULL, convertedAt {$v(40)} NULL, reversedAt {$v(40)} NULL, reversedBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_commission_policies'] = "CREATE TABLE IF NOT EXISTS crm_commission_policies (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', teamId {$v()} NULL, mode {$v(30)} NOT NULL DEFAULT 'closer', ratePercent {$dec} DEFAULT 0, ownerSharePercent {$dec} DEFAULT 0, closerSharePercent {$dec} DEFAULT 100, contributorSharePercent {$dec} DEFAULT 0, status {$v(20)} NOT NULL DEFAULT 'active', updatedBy {$v()} NULL, updatedAt {$v(40)} NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Coupons and promotional codes ----
    $tables['coupons'] = "CREATE TABLE IF NOT EXISTS coupons (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'all', code {$v(60)} NOT NULL, batchId {$v()} NULL, discountType {$v(20)} NOT NULL DEFAULT 'percent', discountValue {$dec} NOT NULL DEFAULT 0, appliesTo {$v(30)} NOT NULL DEFAULT 'any', planId {$v()} NULL, audience {$v(30)} NOT NULL DEFAULT 'any', campaign {$v(120)} NULL, isReferral {$int} DEFAULT 0, referrerStudentId {$v()} NULL, startsAt {$v(40)} NULL, expiresAt {$v(40)} NULL, usageLimit {$int} NULL, perCustomerLimit {$int} DEFAULT 1, usedCount {$int} NOT NULL DEFAULT 0, minPurchase {$dec} DEFAULT 0, maxDiscount {$dec} NULL, status {$v(20)} NOT NULL DEFAULT 'active', description TEXT NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['coupon_redemptions'] = "CREATE TABLE IF NOT EXISTS coupon_redemptions (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', couponId {$v()} NOT NULL, code {$v(60)} NOT NULL, customerId {$v()} NULL, customerName {$v(180)} NULL, referenceType {$v(40)} NULL, referenceId {$v()} NULL, orderAmount {$dec} DEFAULT 0, discountAmount {$dec} DEFAULT 0, status {$v(20)} NOT NULL DEFAULT 'redeemed', redeemedBy {$v()} NULL, reversedBy {$v()} NULL, reversedAt {$v(40)} NULL, reason TEXT NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['coupon_batches'] = "CREATE TABLE IF NOT EXISTS coupon_batches (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', prefix {$v(30)} NULL, quantity {$int} DEFAULT 0, paramsJson {$txt} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['crm_campaigns'] = "CREATE TABLE IF NOT EXISTS crm_campaigns (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', name {$v(160)} NOT NULL, source {$v(80)} NULL, channel {$v(40)} NULL, budget {$dec} DEFAULT 0, startDate {$v(40)} NULL, endDate {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";

    // ---- PT confirmation workflow ----
    $tables['pt_session_events'] = "CREATE TABLE IF NOT EXISTS pt_session_events (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', sessionId {$v()} NOT NULL, action {$v(60)} NOT NULL, fromStatus {$v(50)} NULL, toStatus {$v(50)} NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, actorRole {$v(40)} NULL, note TEXT NULL, metaJson {$txt} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['pt_session_disputes'] = "CREATE TABLE IF NOT EXISTS pt_session_disputes (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', sessionId {$v()} NOT NULL, raisedBy {$v()} NULL, raisedByName {$v(160)} NULL, reason TEXT NOT NULL, status {$v(30)} NOT NULL DEFAULT 'open', resolution TEXT NULL, resolvedBy {$v()} NULL, resolvedAt {$v(40)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['pt_workflow_settings'] = "CREATE TABLE IF NOT EXISTS pt_workflow_settings (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', confirmationDeadlineHours {$int} DEFAULT 24, reminderIntervalHours {$int} DEFAULT 6, maxReminders {$int} DEFAULT 2, autoEscalateAfterHours {$int} DEFAULT 48, trainerReleaseMode {$v(40)} DEFAULT 'terminal_or_manager', updatedBy {$v()} NULL, updatedAt {$v(40)} NULL){$suffix}";

    // ---- PT finance module ----
    $tables['pt_packages'] = "CREATE TABLE IF NOT EXISTS pt_packages (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', name {$v(160)} NOT NULL, sessionCount {$int} DEFAULT 0, price {$dec} DEFAULT 0, validityDays {$int} DEFAULT 90, trainerId {$v()} NULL, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['pt_client_invoices'] = "CREATE TABLE IF NOT EXISTS pt_client_invoices (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', invoiceNo {$v(80)} NOT NULL, memberId {$v()} NULL, clientName {$v(180)} NOT NULL, clientEmail {$v(180)} NULL, clientPhone {$v(60)} NULL, trainerId {$v()} NULL, packageId {$v()} NULL, invoiceType {$v(40)} NOT NULL DEFAULT 'package', issueDate {$v(40)} NULL, dueDate {$v(40)} NULL, subtotal {$dec} DEFAULT 0, discount {$dec} DEFAULT 0, taxRate {$dec} DEFAULT 0, taxAmount {$dec} DEFAULT 0, total {$dec} DEFAULT 0, paidAmount {$dec} DEFAULT 0, balance {$dec} DEFAULT 0, currency {$v(10)} DEFAULT 'INR', status {$v(30)} NOT NULL DEFAULT 'issued', notes TEXT NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['pt_invoice_items'] = "CREATE TABLE IF NOT EXISTS pt_invoice_items (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', invoiceId {$v()} NOT NULL, description {$v(240)} NOT NULL, quantity {$dec} DEFAULT 1, unitRate {$dec} DEFAULT 0, discount {$dec} DEFAULT 0, taxRate {$dec} DEFAULT 0, lineTotal {$dec} DEFAULT 0, sessionCount {$int} DEFAULT 0, packageId {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['pt_payments'] = "CREATE TABLE IF NOT EXISTS pt_payments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', invoiceId {$v()} NOT NULL, amount {$dec} NOT NULL DEFAULT 0, method {$v(40)} DEFAULT 'cash', reference {$v(120)} NULL, paidAt {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'recorded', notes TEXT NULL, recordedBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['pt_trainer_rates'] = "CREATE TABLE IF NOT EXISTS pt_trainer_rates (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', trainerId {$v()} NOT NULL, sessionRate {$dec} DEFAULT 0, commissionPct {$dec} DEFAULT 0, monthlyRetainer {$dec} DEFAULT 0, effectiveFrom {$v(40)} NULL, effectiveTo {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['pt_trainer_settlements'] = "CREATE TABLE IF NOT EXISTS pt_trainer_settlements (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', settlementNo {$v(80)} NOT NULL, trainerId {$v()} NOT NULL, trainerName {$v(160)} NULL, periodStart {$v(40)} NULL, periodEnd {$v(40)} NULL, grossCompensation {$dec} DEFAULT 0, commissionAmount {$dec} DEFAULT 0, adjustments {$dec} DEFAULT 0, deductions {$dec} DEFAULT 0, netPayable {$dec} DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'draft', approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, paidAt {$v(40)} NULL, paymentRef {$v(120)} NULL, documentLabel {$v(80)} DEFAULT 'Trainer Settlement Statement', notes TEXT NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['pt_settlement_items'] = "CREATE TABLE IF NOT EXISTS pt_settlement_items (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', settlementId {$v()} NOT NULL, sessionId {$v()} NULL, serviceDate {$v(40)} NULL, clientId {$v()} NULL, serviceType {$v(60)} DEFAULT 'PT Session', quantity {$dec} DEFAULT 1, rate {$dec} DEFAULT 0, amount {$dec} DEFAULT 0, notes TEXT NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Payroll ----
    $tables['payroll_profiles'] = "CREATE TABLE IF NOT EXISTS payroll_profiles (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', userId {$v()} NOT NULL, employeeCode {$v(60)} NULL, designation {$v(120)} NULL, department {$v(120)} NULL, employmentType {$v(40)} DEFAULT 'full_time', payType {$v(30)} DEFAULT 'monthly', baseSalary {$dec} DEFAULT 0, currency {$v(10)} DEFAULT 'INR', bankName {$v(120)} NULL, bankAccountLast4 {$v(10)} NULL, pan {$v(20)} NULL, uan {$v(30)} NULL, pfEnabled {$int} DEFAULT 0, professionalTaxEnabled {$int} DEFAULT 0, attendanceLinked {$int} DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'active', effectiveFrom {$v(40)} NULL, notes TEXT NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['payroll_structures'] = "CREATE TABLE IF NOT EXISTS payroll_structures (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', payrollProfileId {$v()} NOT NULL, componentName {$v(120)} NOT NULL, componentType {$v(30)} NOT NULL DEFAULT 'earning', calcType {$v(30)} NOT NULL DEFAULT 'fixed', amount {$dec} DEFAULT 0, taxable {$int} DEFAULT 1, sortOrder {$int} DEFAULT 1, status {$v(30)} NOT NULL DEFAULT 'active', createdAt {$v(40)} NULL){$suffix}";
    $tables['payroll_periods'] = "CREATE TABLE IF NOT EXISTS payroll_periods (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'all', month {$v(10)} NOT NULL, startDate {$v(40)} NULL, endDate {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'open', notes TEXT NULL, approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, lockedAt {$v(40)} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['payroll_items'] = "CREATE TABLE IF NOT EXISTS payroll_items (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', periodId {$v()} NOT NULL, userId {$v()} NOT NULL, profileId {$v()} NULL, employeeName {$v(160)} NULL, employeeCode {$v(60)} NULL, baseSalary {$dec} DEFAULT 0, allowances {$dec} DEFAULT 0, incentives {$dec} DEFAULT 0, bonuses {$dec} DEFAULT 0, overtimeAmount {$dec} DEFAULT 0, otherEarnings {$dec} DEFAULT 0, leaveDeduction {$dec} DEFAULT 0, otherDeductions {$dec} DEFAULT 0, grossEarnings {$dec} DEFAULT 0, totalDeductions {$dec} DEFAULT 0, netPay {$dec} DEFAULT 0, attendanceDays {$dec} DEFAULT 0, lopDays {$dec} DEFAULT 0, earningsJson {$txt} NULL, deductionsJson {$txt} NULL, validationErrorsJson {$txt} NULL, status {$v(30)} NOT NULL DEFAULT 'draft', calculatedAt {$v(40)} NULL, approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, paidAt {$v(40)} NULL, paidAmount {$dec} DEFAULT 0, paymentMethod {$v(40)} NULL, paymentRef {$v(120)} NULL, payslipNo {$v(80)} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['payroll_adjustments'] = "CREATE TABLE IF NOT EXISTS payroll_adjustments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', periodId {$v()} NOT NULL, userId {$v()} NOT NULL, adjustmentType {$v(40)} NOT NULL DEFAULT 'bonus', amount {$dec} DEFAULT 0, reason TEXT NULL, status {$v(30)} NOT NULL DEFAULT 'pending', createdBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['payroll_payslips'] = "CREATE TABLE IF NOT EXISTS payroll_payslips (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', periodId {$v()} NOT NULL, payrollItemId {$v()} NOT NULL, userId {$v()} NOT NULL, payslipNo {$v(80)} NOT NULL, issueDate {$v(40)} NULL, gross {$dec} DEFAULT 0, deductions {$dec} DEFAULT 0, net {$dec} DEFAULT 0, currency {$v(10)} DEFAULT 'INR', snapshotJson {$txt} NULL, pdfHash {$v(64)} NULL, status {$v(30)} NOT NULL DEFAULT 'issued', generatedBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Customer invoices ----
    $tables['ent_invoice_sequences'] = "CREATE TABLE IF NOT EXISTS ent_invoice_sequences (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', legalEntityId {$v(80)} DEFAULT 'default', seriesKey {$v(120)} NOT NULL, prefix {$v(40)} NOT NULL DEFAULT 'INV', nextNumber {$int} NOT NULL DEFAULT 1, fiscalYear {$v(20)} NULL, resetPolicy {$v(30)} DEFAULT 'never', updatedAt {$v(40)} NULL){$suffix}";
    $tables['customer_invoices'] = "CREATE TABLE IF NOT EXISTS customer_invoices (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', legalEntityId {$v(80)} DEFAULT 'default', invoiceNo {$v(80)} NOT NULL, customerId {$v()} NULL, customerName {$v(180)} NOT NULL, billingAddress TEXT NULL, customerEmail {$v(180)} NULL, customerPhone {$v(60)} NULL, customerGstin {$v(30)} NULL, invoiceDate {$v(40)} NULL, dueDate {$v(40)} NULL, currency {$v(10)} DEFAULT 'INR', subtotal {$dec} DEFAULT 0, discountAmount {$dec} DEFAULT 0, taxRate {$dec} DEFAULT 0, taxAmount {$dec} DEFAULT 0, roundOff {$dec} DEFAULT 0, total {$dec} DEFAULT 0, paidAmount {$dec} DEFAULT 0, balance {$dec} DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'issued', paymentStatus {$v(30)} NOT NULL DEFAULT 'unpaid', notes TEXT NULL, terms TEXT NULL, templateCode {$v(40)} DEFAULT 'oxyfit_invoice', issuedBy {$v()} NULL, issuedAt {$v(40)} NULL, cancelledAt {$v(40)} NULL, cancelledBy {$v()} NULL, cancelReason TEXT NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['customer_invoice_items'] = "CREATE TABLE IF NOT EXISTS customer_invoice_items (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', invoiceId {$v()} NOT NULL, itemType {$v(40)} DEFAULT 'service', description {$v(240)} NOT NULL, hsnSac {$v(30)} NULL, quantity {$dec} DEFAULT 1, unit {$v(30)} NULL, rate {$dec} DEFAULT 0, discountPct {$dec} DEFAULT 0, discountAmount {$dec} DEFAULT 0, taxRate {$dec} DEFAULT 0, taxAmount {$dec} DEFAULT 0, lineTotal {$dec} DEFAULT 0, sortOrder {$int} DEFAULT 1, createdAt {$v(40)} NULL){$suffix}";
    $tables['customer_invoice_payments'] = "CREATE TABLE IF NOT EXISTS customer_invoice_payments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', invoiceId {$v()} NOT NULL, amount {$dec} NOT NULL DEFAULT 0, method {$v(40)} DEFAULT 'cash', reference {$v(120)} NULL, paidAt {$v(40)} NULL, notes TEXT NULL, status {$v(30)} NOT NULL DEFAULT 'recorded', recordedBy {$v()} NULL, voidedBy {$v()} NULL, voidedAt {$v(40)} NULL, voidReason TEXT NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['customer_invoice_adjustments'] = "CREATE TABLE IF NOT EXISTS customer_invoice_adjustments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', invoiceId {$v()} NOT NULL, adjustmentNo {$v(80)} NOT NULL, adjustmentType {$v(30)} NOT NULL DEFAULT 'credit_note', amount {$dec} NOT NULL DEFAULT 0, reason TEXT NULL, status {$v(30)} NOT NULL DEFAULT 'pending', approvedBy {$v()} NULL, approvedAt {$v(40)} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Custom roles / history ----
    $tables['custom_role_history'] = "CREATE TABLE IF NOT EXISTS custom_role_history (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', roleKey {$v(80)} NOT NULL, action {$v(60)} NOT NULL, beforeJson {$txt} NULL, afterJson {$txt} NULL, changedBy {$v()} NULL, changedByName {$v(160)} NULL, note TEXT NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['user_role_history'] = "CREATE TABLE IF NOT EXISTS user_role_history (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, fromRole {$v(80)} NULL, toRole {$v(80)} NULL, changedBy {$v()} NULL, reason TEXT NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Geography / salesperson access control ----
    $tables['geo_locations'] = "CREATE TABLE IF NOT EXISTS geo_locations (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', name {$v(180)} NOT NULL, address TEXT NULL, latitude {$coord} DEFAULT 0, longitude {$coord} DEFAULT 0, radiusMeters {$int} DEFAULT 2000, status {$v(30)} NOT NULL DEFAULT 'active', createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['user_geo_assignments'] = "CREATE TABLE IF NOT EXISTS user_geo_assignments (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, locationId {$v()} NOT NULL, branchId {$v()} DEFAULT 'HQ', maxRadiusMeters {$int} DEFAULT 2000, enforceLogin {$int} DEFAULT 1, enforceSalesOps {$int} DEFAULT 1, consentGivenAt {$v(40)} NULL, consentVersion {$v(20)} NULL, status {$v(30)} NOT NULL DEFAULT 'active', assignedBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['geo_validation_log'] = "CREATE TABLE IF NOT EXISTS geo_validation_log (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NULL, locationId {$v()} NULL, purpose {$v(40)} NOT NULL DEFAULT 'login', latitude {$coord} NULL, longitude {$coord} NULL, accuracyMeters {$dec} NULL, distanceMeters {$dec} NULL, method {$v(60)} DEFAULT 'browser_geolocation', confidence {$v(30)} DEFAULT 'medium', result {$v(30)} NOT NULL DEFAULT 'denied', reason {$v(240)} NULL, ipAddress {$v(80)} NULL, deviceHash {$v(120)} NULL, clientTimestamp {$v(60)} NULL, serverTimestamp {$v(40)} NULL, payloadHash {$v(100)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['geo_override_exceptions'] = "CREATE TABLE IF NOT EXISTS geo_override_exceptions (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, grantedBy {$v()} NULL, reason TEXT NOT NULL, scope {$v(40)} DEFAULT 'login_and_sales', expiresAt {$v(40)} NOT NULL, status {$v(30)} NOT NULL DEFAULT 'active', revokedBy {$v()} NULL, revokedAt {$v(40)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['geo_exception_requests'] = "CREATE TABLE IF NOT EXISTS geo_exception_requests (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, branchId {$v()} NULL, validationId {$v()} NOT NULL, purpose {$v(40)} NOT NULL DEFAULT 'login', reason TEXT NOT NULL, status {$v(20)} NOT NULL DEFAULT 'pending', distanceMeters {$dec} NULL, accuracyMeters {$dec} NULL, ipAddress {$v(80)} NULL, requestedAt {$v(40)} NOT NULL, decidedBy {$v()} NULL, decidedAt {$v(40)} NULL, decisionNote TEXT NULL, overrideId {$v()} NULL, overrideExpiresAt {$v(40)} NULL){$suffix}";
    $tables['geo_consents'] = "CREATE TABLE IF NOT EXISTS geo_consents (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NOT NULL, consentVersion {$v(20)} NOT NULL, purpose {$v(180)} NULL, grantedAt {$v(40)} NULL, revokedAt {$v(40)} NULL, ipAddress {$v(80)} NULL){$suffix}";

    // ---- Enriched audit/auth session metadata ----
    $tables['audit_exports'] = "CREATE TABLE IF NOT EXISTS audit_exports (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', userId {$v()} NULL, format {$v(20)} NOT NULL DEFAULT 'csv', filtersJson {$txt} NULL, rowCount {$int} DEFAULT 0, createdAt {$v(40)} NULL){$suffix}";
    $tables['audit_retention_policy'] = "CREATE TABLE IF NOT EXISTS audit_retention_policy (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', retentionDays {$int} NOT NULL DEFAULT 365, immutable {$int} NOT NULL DEFAULT 1, updatedBy {$v()} NULL, updatedAt {$v(40)} NULL){$suffix}";

    // ---- Payment refunds and gateway reconciliation ----
    $tables['payment_refunds'] = "CREATE TABLE IF NOT EXISTS payment_refunds (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', paymentOrderId {$v()} NOT NULL, invoiceId {$v()} NULL, studentId {$v()} NULL, studentName {$v(180)} NULL, provider {$v(30)} NOT NULL, method {$v(20)} NOT NULL DEFAULT 'gateway', amount {$dec} NOT NULL DEFAULT 0, currency {$v(10)} NOT NULL DEFAULT 'INR', reason TEXT NULL, status {$v(20)} NOT NULL DEFAULT 'requested', requestedBy {$v()} NULL, requestedByName {$v(160)} NULL, decidedBy {$v()} NULL, decidedByName {$v(160)} NULL, decidedAt {$v(40)} NULL, decisionNote TEXT NULL, selfApproved {$int} DEFAULT 0, providerRefundId {$v(120)} NULL, providerStatus {$v(40)} NULL, providerPayload {$txt} NULL, payoutReference {$v(120)} NULL, failureReason TEXT NULL, attempts {$int} NOT NULL DEFAULT 0, lastCheckedAt {$v(40)} NULL, completedAt {$v(40)} NULL, ledgerEntryId {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['payment_reconciliation_runs'] = "CREATE TABLE IF NOT EXISTS payment_reconciliation_runs (id {$pk}, institutionId {$v()} NULL, triggerSource {$v(20)} NOT NULL DEFAULT 'manual', startedBy {$v()} NULL, checkedCount {$int} DEFAULT 0, matchedCount {$int} DEFAULT 0, fixedCount {$int} DEFAULT 0, mismatchCount {$int} DEFAULT 0, errorCount {$int} DEFAULT 0, startedAt {$v(40)} NULL, finishedAt {$v(40)} NULL){$suffix}";
    $tables['payment_reconciliation_items'] = "CREATE TABLE IF NOT EXISTS payment_reconciliation_items (id {$pk}, runId {$v()} NOT NULL, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', entityType {$v(20)} NOT NULL DEFAULT 'order', entityId {$v()} NOT NULL, provider {$v(30)} NULL, localStatus {$v(30)} NULL, providerStatus {$v(40)} NULL, outcome {$v(20)} NOT NULL, note TEXT NULL, createdAt {$v(40)} NULL){$suffix}";

    $tables['pt_trainer_leave'] = "CREATE TABLE IF NOT EXISTS pt_trainer_leave (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', trainerId {$v()} NOT NULL, startDate {$v(20)} NOT NULL, endDate {$v(20)} NOT NULL, reason TEXT NULL, status {$v(20)} NOT NULL DEFAULT 'pending', requestedBy {$v()} NULL, decidedBy {$v()} NULL, decidedAt {$v(40)} NULL, decisionNote TEXT NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['membership_events'] = "CREATE TABLE IF NOT EXISTS membership_events (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', studentId {$v()} NOT NULL, action {$v(30)} NOT NULL, fromPlan {$v(80)} NULL, toPlan {$v(80)} NULL, fromExpiresAt {$v(40)} NULL, toExpiresAt {$v(40)} NULL, freezeFrom {$v(20)} NULL, freezeUntil {$v(20)} NULL, amount {$dec} DEFAULT 0, reason TEXT NULL, sourceRef {$v(120)} NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['attendance_access_log'] = "CREATE TABLE IF NOT EXISTS attendance_access_log (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', studentId {$v()} NULL, method {$v(20)} NOT NULL DEFAULT 'manual', decision {$v(20)} NOT NULL, reasonCode {$v(40)} NULL, overrideBy {$v()} NULL, overrideReason TEXT NULL, attendanceId {$v()} NULL, actorId {$v()} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['payment_webhook_events'] = "CREATE TABLE IF NOT EXISTS payment_webhook_events (id {$pk}, provider {$v(30)} NOT NULL, eventKey {$v(190)} NOT NULL, eventType {$v(80)} NULL, orderId {$v()} NULL, outcome {$v(20)} NOT NULL DEFAULT 'processing', note {$v(300)} NULL, attempts {$int} DEFAULT 1, receivedAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";

    // ---- Messaging consent and opt-out ----
    $tables['communication_consents'] = "CREATE TABLE IF NOT EXISTS communication_consents (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', channel {$v(20)} NOT NULL, address {$v(190)} NOT NULL, purpose {$v(20)} NOT NULL DEFAULT 'service', status {$v(20)} NOT NULL DEFAULT 'granted', subjectType {$v(30)} NULL, subjectId {$v()} NULL, subjectName {$v(180)} NULL, source {$v(40)} NULL, evidence TEXT NULL, recordedBy {$v()} NULL, recordedByName {$v(160)} NULL, grantedAt {$v(40)} NULL, revokedAt {$v(40)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";

    // ---- Inventory, retail and equipment ----
    $tables['inventory_products'] = "CREATE TABLE IF NOT EXISTS inventory_products (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', sku {$v(80)} NOT NULL, name {$v(190)} NOT NULL, category {$v(40)} NOT NULL DEFAULT 'merchandise', unit {$v(20)} NOT NULL DEFAULT 'pcs', salePrice {$dec} NOT NULL DEFAULT 0, costPrice {$dec} NOT NULL DEFAULT 0, taxRate {$dec} NOT NULL DEFAULT 0, hsnCode {$v(20)} NULL, reorderLevel {$dec} NOT NULL DEFAULT 0, vendorId {$v()} NULL, description TEXT NULL, status {$v(20)} NOT NULL DEFAULT 'active', isDemo {$int} DEFAULT 0, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['inventory_stock'] = "CREATE TABLE IF NOT EXISTS inventory_stock (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', productId {$v()} NOT NULL, quantity {$dec} NOT NULL DEFAULT 0, updatedAt {$v(40)} NULL){$suffix}";
    $tables['inventory_movements'] = "CREATE TABLE IF NOT EXISTS inventory_movements (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', productId {$v()} NOT NULL, movementType {$v(20)} NOT NULL, quantity {$dec} NOT NULL, unitCost {$dec} DEFAULT 0, balanceAfter {$dec} NOT NULL DEFAULT 0, referenceType {$v(30)} NULL, referenceId {$v()} NULL, note TEXT NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['inventory_purchases'] = "CREATE TABLE IF NOT EXISTS inventory_purchases (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', purchaseNo {$v(60)} NOT NULL, vendorId {$v()} NULL, vendorName {$v(190)} NULL, supplierInvoiceRef {$v(80)} NULL, purchaseDate {$v(20)} NOT NULL, status {$v(20)} NOT NULL DEFAULT 'received', subtotal {$dec} NOT NULL DEFAULT 0, taxAmount {$dec} NOT NULL DEFAULT 0, total {$dec} NOT NULL DEFAULT 0, notes TEXT NULL, cancelReason TEXT NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['inventory_purchase_items'] = "CREATE TABLE IF NOT EXISTS inventory_purchase_items (id {$pk}, purchaseId {$v()} NOT NULL, productId {$v()} NOT NULL, productName {$v(190)} NULL, quantity {$dec} NOT NULL, unitCost {$dec} NOT NULL DEFAULT 0, taxRate {$dec} NOT NULL DEFAULT 0, lineTotal {$dec} NOT NULL DEFAULT 0){$suffix}";
    $tables['inventory_transfers'] = "CREATE TABLE IF NOT EXISTS inventory_transfers (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', transferNo {$v(60)} NOT NULL, fromBranchId {$v()} NOT NULL, toBranchId {$v()} NOT NULL, status {$v(20)} NOT NULL DEFAULT 'completed', itemsJson {$txt} NULL, notes TEXT NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['inventory_sales'] = "CREATE TABLE IF NOT EXISTS inventory_sales (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', saleNo {$v(60)} NOT NULL, customerName {$v(190)} NULL, studentId {$v()} NULL, paymentMethod {$v(30)} NOT NULL DEFAULT 'Cash', subtotal {$dec} NOT NULL DEFAULT 0, discount {$dec} NOT NULL DEFAULT 0, taxAmount {$dec} NOT NULL DEFAULT 0, total {$dec} NOT NULL DEFAULT 0, costTotal {$dec} NOT NULL DEFAULT 0, status {$v(20)} NOT NULL DEFAULT 'completed', ledgerEntryId {$v()} NULL, voidReason TEXT NULL, voidedBy {$v()} NULL, voidedAt {$v(40)} NULL, notes TEXT NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";
    $tables['inventory_sale_items'] = "CREATE TABLE IF NOT EXISTS inventory_sale_items (id {$pk}, saleId {$v()} NOT NULL, productId {$v()} NOT NULL, productName {$v(190)} NULL, quantity {$dec} NOT NULL, unitPrice {$dec} NOT NULL DEFAULT 0, unitCost {$dec} NOT NULL DEFAULT 0, taxRate {$dec} NOT NULL DEFAULT 0, lineTotal {$dec} NOT NULL DEFAULT 0){$suffix}";
    $tables['equipment_maintenance'] = "CREATE TABLE IF NOT EXISTS equipment_maintenance (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} DEFAULT 'HQ', assetId {$v()} NOT NULL, maintenanceType {$v(20)} NOT NULL DEFAULT 'preventive', scheduledFor {$v(20)} NULL, completedAt {$v(40)} NULL, status {$v(20)} NOT NULL DEFAULT 'scheduled', cost {$dec} DEFAULT 0, vendorId {$v()} NULL, performedBy {$v(160)} NULL, notes TEXT NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['equipment_allocations'] = "CREATE TABLE IF NOT EXISTS equipment_allocations (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', assetId {$v()} NOT NULL, fromBranchId {$v()} NULL, toBranchId {$v()} NULL, fromLocation {$v(120)} NULL, toLocation {$v(120)} NULL, note TEXT NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";

    // ---- Data export centre ----
    $tables['data_export_jobs'] = "CREATE TABLE IF NOT EXISTS data_export_jobs (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NULL, userId {$v()} NOT NULL, userName {$v(160)} NULL, dataset {$v(40)} NOT NULL, format {$v(10)} NOT NULL DEFAULT 'csv', fieldsJson {$txt} NULL, filtersJson {$txt} NULL, status {$v(20)} NOT NULL DEFAULT 'queued', rowCount {$int} DEFAULT 0, fileName {$v(190)} NULL, filePath {$v(255)} NULL, fileSize {$int} DEFAULT 0, sha256 {$v(64)} NULL, error TEXT NULL, downloadCount {$int} DEFAULT 0, expiresAt {$v(40)} NULL, createdAt {$v(40)} NULL, startedAt {$v(40)} NULL, completedAt {$v(40)} NULL){$suffix}";

    // ---- Business category engine ----
    $tables['tenant_category_history'] = "CREATE TABLE IF NOT EXISTS tenant_category_history (id {$pk}, institutionId {$v()} NOT NULL, fromCategory {$v(50)} NULL, toCategory {$v(50)} NOT NULL, reason {$v(40)} NOT NULL DEFAULT 'switch', previewJson {$txt} NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, createdAt {$v(40)} NOT NULL){$suffix}";

    // ---- Shared booking foundation (sessions, capacity, waitlist, packs, resources, batches) ----
    $tables['bookable_sessions'] = "CREATE TABLE IF NOT EXISTS bookable_sessions (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', title {$v(180)} NOT NULL, description {$txt} NULL, sessionType {$v(30)} NOT NULL DEFAULT 'class', resourceId {$v()} NULL, instructorName {$v(160)} NULL, startsAt {$v(40)} NOT NULL, endsAt {$v(40)} NOT NULL, capacity {$int} NOT NULL DEFAULT 10, bookedCount {$int} NOT NULL DEFAULT 0, price {$dec} NOT NULL DEFAULT 0, location {$v(190)} NULL, status {$v(30)} NOT NULL DEFAULT 'scheduled', notes {$txt} NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['session_bookings'] = "CREATE TABLE IF NOT EXISTS session_bookings (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', sessionId {$v()} NOT NULL, studentId {$v()} NOT NULL, studentRecordId {$v()} NULL, studentName {$v(180)} NULL, memberUserId {$v()} NULL, status {$v(30)} NOT NULL DEFAULT 'booked', activeMarker {$v(20)} NULL, source {$v(30)} NOT NULL DEFAULT 'staff', memberPackId {$v()} NULL, creditsUsed {$int} NOT NULL DEFAULT 0, notes {$txt} NULL, bookedBy {$v()} NULL, bookedByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL, cancelledAt {$v(40)} NULL, cancelledBy {$v()} NULL, cancelReason {$txt} NULL){$suffix}";
    $tables['booking_waitlist'] = "CREATE TABLE IF NOT EXISTS booking_waitlist (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', sessionId {$v()} NOT NULL, studentId {$v()} NOT NULL, studentRecordId {$v()} NULL, studentName {$v(180)} NULL, memberUserId {$v()} NULL, position {$int} NOT NULL DEFAULT 1, status {$v(30)} NOT NULL DEFAULT 'waiting', activeMarker {$v(20)} NULL, memberPackId {$v()} NULL, promotedBookingId {$v()} NULL, notifiedAt {$v(40)} NULL, notes {$txt} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL, cancelledAt {$v(40)} NULL, cancelReason {$txt} NULL){$suffix}";
    $tables['booking_resources'] = "CREATE TABLE IF NOT EXISTS booking_resources (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', name {$v(180)} NOT NULL, resourceType {$v(30)} NOT NULL DEFAULT 'other', description {$txt} NULL, hourlyRate {$dec} NOT NULL DEFAULT 0, status {$v(30)} NOT NULL DEFAULT 'active', createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['resource_bookings'] = "CREATE TABLE IF NOT EXISTS resource_bookings (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', resourceId {$v()} NOT NULL, studentId {$v()} NULL, studentRecordId {$v()} NULL, studentName {$v(180)} NULL, memberUserId {$v()} NULL, startsAt {$v(40)} NOT NULL, endsAt {$v(40)} NOT NULL, status {$v(30)} NOT NULL DEFAULT 'booked', quotedAmount {$dec} NOT NULL DEFAULT 0, notes {$txt} NULL, createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL, cancelledAt {$v(40)} NULL, cancelledBy {$v()} NULL, cancelReason {$txt} NULL){$suffix}";
    $tables['class_packs'] = "CREATE TABLE IF NOT EXISTS class_packs (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', name {$v(180)} NOT NULL, description {$txt} NULL, credits {$int} NOT NULL DEFAULT 1, price {$dec} NOT NULL DEFAULT 0, validityDays {$int} NOT NULL DEFAULT 90, status {$v(30)} NOT NULL DEFAULT 'active', createdBy {$v()} NULL, createdByName {$v(160)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['member_class_packs'] = "CREATE TABLE IF NOT EXISTS member_class_packs (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', branchId {$v()} NOT NULL DEFAULT 'HQ', packId {$v()} NOT NULL, packName {$v(180)} NULL, studentId {$v()} NOT NULL, studentRecordId {$v()} NULL, studentName {$v(180)} NULL, creditsTotal {$int} NOT NULL DEFAULT 0, creditsRemaining {$int} NOT NULL DEFAULT 0, pricePaid {$dec} NOT NULL DEFAULT 0, purchasedAt {$v(40)} NULL, expiresAt {$v(40)} NULL, status {$v(30)} NOT NULL DEFAULT 'active', sourceRef {$v(120)} NULL, createdBy {$v()} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL){$suffix}";
    $tables['class_pack_ledger'] = "CREATE TABLE IF NOT EXISTS class_pack_ledger (id {$pk}, institutionId {$v()} NOT NULL DEFAULT 'inst_default', memberPackId {$v()} NOT NULL, studentId {$v()} NULL, bookingId {$v()} NULL, entryType {$v(30)} NOT NULL DEFAULT 'consume', creditsDelta {$int} NOT NULL DEFAULT 0, balanceAfter {$int} NOT NULL DEFAULT 0, note {$txt} NULL, actorId {$v()} NULL, actorName {$v(160)} NULL, createdAt {$v(40)} NULL){$suffix}";

    return $tables;
}

function oxyfitEnterpriseIndexes(string $driver): array {
    $mysql = $driver === 'mysql';
    $idx = [];
    $idx['idx_tenant_category_history'] = ['tenant_category_history', ['institutionId', 'createdAt']];
    // Tenant and branch scope for global search and role dashboards.
    $idx['idx_students_scope'] = ['students', ['institutionId', 'branchId']];
    $idx['idx_students_code'] = ['students', ['institutionId', 'studentId']];
    $idx['idx_students_expiry'] = ['students', ['institutionId', 'membershipExpiresAt']];
    $idx['idx_users_scope'] = ['users', ['institutionId', 'branchId']];
    $idx['idx_financials_scope'] = ['financials', ['institutionId', 'branchId', 'date']];
    $idx['idx_financials_invoice'] = ['financials', ['institutionId', 'invoiceId']];
    $idx['idx_attendance_day'] = ['attendance', ['institutionId', 'date', 'branchId']];
    $idx['idx_enquiries_scope'] = ['enquiries', ['institutionId', 'branchId']];
    $idx['idx_crm_ownership_enquiry'] = ['crm_lead_ownership', ['institutionId', 'enquiryId']];
    $idx['idx_crm_handovers_enquiry'] = ['crm_handovers', ['institutionId', 'enquiryId', 'createdAt']];
    $idx['idx_crm_followups_due'] = ['crm_followups', ['institutionId', 'ownerUserId', 'status', 'dueAt']];
    $idx['idx_crm_followups_enquiry'] = ['crm_followups', ['enquiryId', 'status']];
    $idx['idx_crm_automation_runs_key'] = ['crm_automation_runs', ['actionKey'], true];
    $idx['idx_payment_webhook_events_key'] = ['payment_webhook_events', ['provider', 'eventKey'], true];
    $idx['idx_pt_trainer_leave_trainer'] = ['pt_trainer_leave', ['institutionId', 'trainerId', 'startDate']];
    $idx['idx_membership_events_member'] = ['membership_events', ['institutionId', 'studentId', 'createdAt']];
    $idx['idx_attendance_access_log'] = ['attendance_access_log', ['institutionId', 'createdAt']];
    $idx['idx_crm_saved_views_user'] = ['crm_saved_views', ['institutionId', 'userId']];
    $idx['idx_crm_team_members_team'] = ['crm_team_members', ['teamId', 'userId'], true];
    $idx['idx_crm_conversions_enquiry'] = ['crm_conversions', ['institutionId', 'enquiryId', 'status']];
    $idx['idx_crm_commission_policies_scope'] = ['crm_commission_policies', ['institutionId', 'teamId']];
    $idx['idx_pt_session_events_session'] = ['pt_session_events', ['sessionId', 'createdAt']];
    $idx['idx_pt_invoices_no'] = ['pt_client_invoices', ['institutionId', 'invoiceNo'], true];
    $idx['idx_pt_invoice_items_invoice'] = ['pt_invoice_items', ['invoiceId']];
    $idx['idx_pt_payments_invoice'] = ['pt_payments', ['invoiceId', 'status']];
    $idx['idx_pt_settlements_trainer'] = ['pt_trainer_settlements', ['institutionId', 'trainerId', 'status']];
    $idx['idx_pt_settlement_items_settlement'] = ['pt_settlement_items', ['settlementId']];
    $idx['idx_payroll_profiles_user'] = ['payroll_profiles', ['institutionId', 'userId'], true];
    $idx['idx_payroll_periods_month'] = ['payroll_periods', ['institutionId', 'month', 'branchId'], true];
    $idx['idx_payroll_items_period_user'] = ['payroll_items', ['periodId', 'userId'], true];
    $idx['idx_payroll_payslips_no'] = ['payroll_payslips', ['institutionId', 'payslipNo'], true];
    $idx['idx_payroll_payslips_item'] = ['payroll_payslips', ['payrollItemId'], true];
    $idx['idx_customer_invoices_no'] = ['customer_invoices', ['institutionId', 'invoiceNo'], true];
    $idx['idx_customer_invoice_items_invoice'] = ['customer_invoice_items', ['invoiceId']];
    $idx['idx_customer_invoice_payments_invoice'] = ['customer_invoice_payments', ['invoiceId', 'status']];
    $idx['idx_customer_invoice_adjustments_invoice'] = ['customer_invoice_adjustments', ['invoiceId']];
    $idx['idx_custom_role_history_key'] = ['custom_role_history', ['institutionId', 'roleKey', 'createdAt']];
    $idx['idx_geo_assignments_user'] = ['user_geo_assignments', ['institutionId', 'userId', 'status']];
    $idx['idx_geo_validation_user'] = ['geo_validation_log', ['institutionId', 'userId', 'createdAt']];
    $idx['idx_geo_validation_payload'] = ['geo_validation_log', ['payloadHash'], true];
    $idx['idx_geo_override_user'] = ['geo_override_exceptions', ['institutionId', 'userId', 'status', 'expiresAt']];
    $idx['idx_geo_exception_validation'] = ['geo_exception_requests', ['validationId'], true];
    $idx['idx_geo_exception_status'] = ['geo_exception_requests', ['institutionId', 'status', 'requestedAt']];
    $idx['idx_ent_invoice_seq'] = ['ent_invoice_sequences', ['institutionId', 'legalEntityId', 'seriesKey'], true];
    $idx['idx_crm_pipelines_key'] = ['crm_pipelines', ['institutionId', 'pipelineKey'], true];
    $idx['idx_crm_stages_key'] = ['crm_pipeline_stages', ['institutionId', 'pipelineKey', 'stageKey'], true];
    $idx['idx_enquiries_lead_code'] = ['enquiries', ['leadCode'], true];
    $idx['idx_enquiries_pipeline_stage'] = ['enquiries', ['institutionId', 'pipelineKey', 'stage']];
    $idx['idx_enquiries_inst_created'] = ['enquiries', ['institutionId', 'createdAt']];
    $idx['idx_coupons_code'] = ['coupons', ['institutionId', 'code'], true];
    $idx['idx_coupons_status'] = ['coupons', ['institutionId', 'status', 'expiresAt']];
    $idx['idx_coupon_redemptions_coupon'] = ['coupon_redemptions', ['couponId', 'status']];
    $idx['idx_coupon_redemptions_customer'] = ['coupon_redemptions', ['institutionId', 'customerId', 'couponId']];
    $idx['idx_payment_refunds_order'] = ['payment_refunds', ['paymentOrderId', 'status']];
    $idx['idx_payment_refunds_inst'] = ['payment_refunds', ['institutionId', 'status', 'createdAt']];
    $idx['idx_payment_refunds_provider_ref'] = ['payment_refunds', ['provider', 'providerRefundId'], true];
    $idx['idx_payment_recon_items_run'] = ['payment_reconciliation_items', ['runId', 'outcome']];
    $idx['idx_comm_consents_addr'] = ['communication_consents', ['institutionId', 'channel', 'address', 'purpose'], true];
    $idx['idx_comm_consents_subject'] = ['communication_consents', ['institutionId', 'subjectId']];
    $idx['idx_inventory_products_sku'] = ['inventory_products', ['institutionId', 'sku'], true];
    $idx['idx_inventory_stock_key'] = ['inventory_stock', ['institutionId', 'branchId', 'productId'], true];
    $idx['idx_inventory_movements_product'] = ['inventory_movements', ['institutionId', 'productId', 'createdAt']];
    $idx['idx_inventory_purchases_no'] = ['inventory_purchases', ['institutionId', 'purchaseNo'], true];
    $idx['idx_inventory_purchase_items'] = ['inventory_purchase_items', ['purchaseId']];
    $idx['idx_inventory_transfers_no'] = ['inventory_transfers', ['institutionId', 'transferNo'], true];
    $idx['idx_inventory_sales_no'] = ['inventory_sales', ['institutionId', 'saleNo'], true];
    $idx['idx_inventory_sale_items'] = ['inventory_sale_items', ['saleId']];
    $idx['idx_equipment_maintenance_asset'] = ['equipment_maintenance', ['institutionId', 'assetId', 'status']];
    $idx['idx_equipment_allocations_asset'] = ['equipment_allocations', ['assetId', 'createdAt']];
    $idx['idx_data_export_jobs_user'] = ['data_export_jobs', ['institutionId', 'userId', 'createdAt']];
    $idx['idx_bookable_sessions_branch'] = ['bookable_sessions', ['institutionId', 'branchId', 'startsAt']];
    $idx['idx_bookable_sessions_resource'] = ['bookable_sessions', ['institutionId', 'resourceId', 'startsAt']];
    $idx['idx_session_bookings_session'] = ['session_bookings', ['sessionId', 'status']];
    $idx['idx_session_bookings_student'] = ['session_bookings', ['institutionId', 'studentId', 'status']];
    $idx['idx_session_bookings_unique_active'] = ['session_bookings', ['sessionId', 'studentId', 'activeMarker'], true];
    $idx['idx_booking_waitlist_queue'] = ['booking_waitlist', ['sessionId', 'status', 'position']];
    $idx['idx_booking_waitlist_unique_active'] = ['booking_waitlist', ['sessionId', 'studentId', 'activeMarker'], true];
    $idx['idx_booking_resources_branch'] = ['booking_resources', ['institutionId', 'branchId', 'status']];
    $idx['idx_resource_bookings_resource'] = ['resource_bookings', ['institutionId', 'resourceId', 'startsAt', 'endsAt']];
    $idx['idx_resource_bookings_student'] = ['resource_bookings', ['institutionId', 'studentId', 'status']];
    $idx['idx_class_packs_branch'] = ['class_packs', ['institutionId', 'branchId', 'status']];
    $idx['idx_member_class_packs_student'] = ['member_class_packs', ['institutionId', 'studentId', 'status']];
    $idx['idx_member_class_packs_expiry'] = ['member_class_packs', ['institutionId', 'expiresAt']];
    $idx['idx_class_pack_ledger_pack'] = ['class_pack_ledger', ['memberPackId', 'createdAt']];
    $idx['idx_class_pack_ledger_booking'] = ['class_pack_ledger', ['bookingId']];
    $idx['idx_training_batches_scope'] = ['training_batches', ['institutionId', 'branchId', 'status']];
    $idx['idx_batch_members_batch'] = ['batch_members', ['batchId', 'status']];
    unset($mysql);
    return $idx;
}

function oxyfitEnterpriseEnsureColumns(PDO $pdo, string $driver): void {
    $columns = [
        ['audit_logs', 'actorName', 'VARCHAR(160) NULL'],
        ['audit_logs', 'beforeJson', 'LONGTEXT NULL'],
        ['crm_followups', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['crm_followups', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['membership_events', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['membership_events', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['customer_invoices', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['customer_invoices', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['pt_assignments', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['pt_assignments', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['pt_sessions', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['inventory_products', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['inventory_stock', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['inventory_stock', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['equipment_assets', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['equipment_assets', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['audit_logs', 'afterJson', 'LONGTEXT NULL'],
        ['whatsapp_configs', 'rateLimitPerMinute', 'INT DEFAULT 30'],
        ['whatsapp_configs', 'appSecretEnc', 'TEXT NULL'],
        ['smtp_profiles', 'rateLimitPerMinute', 'INT DEFAULT 60'],
        ['equipment_assets', 'serialNo', 'VARCHAR(120) NULL'],
        ['equipment_assets', 'location', 'VARCHAR(120) NULL'],
        ['equipment_assets', 'vendorId', 'VARCHAR(80) NULL'],
        ['equipment_assets', 'purchaseDate', 'VARCHAR(20) NULL'],
        ['equipment_assets', 'purchaseCost', 'DECIMAL(14,2) DEFAULT 0'],
        ['equipment_assets', 'warrantyUntil', 'VARCHAR(20) NULL'],
        ['equipment_assets', 'maintenanceIntervalDays', 'INT DEFAULT 0'],
        ['equipment_assets', 'lastMaintenanceAt', 'VARCHAR(40) NULL'],
        ['equipment_assets', 'nextMaintenanceAt', 'VARCHAR(20) NULL'],
        ['equipment_assets', 'createdBy', 'VARCHAR(80) NULL'],
        ['audit_logs', 'status', "VARCHAR(30) DEFAULT 'success'"],
        ['audit_logs', 'timezone', 'VARCHAR(64) NULL'],
        ['branches', 'timezone', 'VARCHAR(64) NULL'],
        ['users', 'timezone', 'VARCHAR(64) NULL'],
        ['audit_logs', 'sessionHash', 'VARCHAR(80) NULL'],
        ['audit_logs', 'browser', 'VARCHAR(80) NULL'],
        ['audit_logs', 'os', 'VARCHAR(80) NULL'],
        ['audit_logs', 'deviceClass', 'VARCHAR(40) NULL'],
        ['audit_logs', 'authMethod', 'VARCHAR(40) NULL'],
        ['audit_logs', 'ipLocation', 'VARCHAR(120) NULL'],
        ['audit_logs', 'gpsVerified', 'TINYINT(1) DEFAULT 0'],
        ['audit_logs', 'geoValidationId', 'VARCHAR(80) NULL'],
        ['audit_logs', 'requestId', 'VARCHAR(80) NULL'],
        ['audit_logs', 'entityRef', 'VARCHAR(120) NULL'],
        ['enquiries', 'currentOwnerId', 'VARCHAR(80) NULL'],
        ['enquiries', 'currentOwnerName', 'VARCHAR(160) NULL'],
        ['enquiries', 'temporaryAssigneeId', 'VARCHAR(80) NULL'],
        ['enquiries', 'actualCloserId', 'VARCHAR(80) NULL'],
        ['enquiries', 'teamId', 'VARCHAR(80) NULL'],
        ['enquiries', 'stage', 'VARCHAR(60) NULL'],
        ['enquiries', 'score', 'INT DEFAULT 0'],
        ['enquiries', 'qualificationStatus', 'VARCHAR(40) NULL'],
        ['enquiries', 'category', 'VARCHAR(80) NULL'],
        ['enquiries', 'campaign', 'VARCHAR(120) NULL'],
        ['enquiries', 'customFieldsJson', 'LONGTEXT NULL'],
        ['enquiries', 'lastActivityAt', 'VARCHAR(40) NULL'],
        ['enquiries', 'ownershipStartedAt', 'VARCHAR(40) NULL'],
        ['enquiries', 'archivedAt', 'VARCHAR(40) NULL'],
        ['enquiries', 'estimatedValue', 'DECIMAL(14,2) DEFAULT 0'],
        ['enquiries', 'leadCode', 'VARCHAR(80) NULL'],
        ['enquiries', 'memberStudentId', 'VARCHAR(80) NULL'],
        ['payment_orders', 'proofJson', 'TEXT NULL'],
        ['payment_orders', 'reconciledAt', 'VARCHAR(40) NULL'],
        ['branches', 'gstin', 'VARCHAR(20) NULL'],
        ['branches', 'gstStateCode', 'VARCHAR(4) NULL'],
        ['customer_invoices', 'supplierName', 'VARCHAR(160) NULL'],
        ['customer_invoices', 'supplierGstin', 'VARCHAR(20) NULL'],
        ['customer_invoices', 'supplierStateCode', 'VARCHAR(4) NULL'],
        ['customer_invoices', 'placeOfSupply', 'VARCHAR(4) NULL'],
        ['customer_invoices', 'taxType', 'VARCHAR(10) NULL'],
        ['customer_invoices', 'cgstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['customer_invoices', 'sgstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['customer_invoices', 'igstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['pt_client_invoices', 'supplierName', 'VARCHAR(160) NULL'],
        ['pt_client_invoices', 'supplierGstin', 'VARCHAR(20) NULL'],
        ['pt_client_invoices', 'supplierStateCode', 'VARCHAR(4) NULL'],
        ['pt_client_invoices', 'placeOfSupply', 'VARCHAR(4) NULL'],
        ['pt_client_invoices', 'taxType', 'VARCHAR(10) NULL'],
        ['pt_client_invoices', 'cgstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['pt_client_invoices', 'sgstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['pt_client_invoices', 'igstAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['payment_orders', 'reconcileStatus', 'VARCHAR(20) NULL'],
        ['financials', 'refundedAmount', 'DECIMAL(14,2) DEFAULT 0'],
        ['financials', 'refundStatus', 'VARCHAR(20) NULL'],
        ['enquiries', 'pipelineKey', "VARCHAR(60) DEFAULT 'default'"],
        ['enquiries', 'formSubmissionId', 'VARCHAR(80) NULL'],
        ['enquiry_activities', 'performerId', 'VARCHAR(80) NULL'],
        ['enquiry_activities', 'performerName', 'VARCHAR(160) NULL'],
        ['crm_teams', 'pipelineKey', 'VARCHAR(60) NULL'],
        ['dynamic_form_submissions', 'purpose', 'VARCHAR(40) NULL'],
        ['dynamic_form_submissions', 'linkedEntityType', 'VARCHAR(40) NULL'],
        ['dynamic_form_submissions', 'linkedEntityId', 'VARCHAR(80) NULL'],
        ['crm_teams', 'distributionRule', "VARCHAR(30) DEFAULT 'manual'"],
        ['crm_teams', 'targetPeriod', "VARCHAR(20) DEFAULT 'monthly'"],
        ['crm_teams', 'targetLeads', 'INT DEFAULT 0'],
        ['crm_teams', 'targetWon', 'INT DEFAULT 0'],
        ['crm_teams', 'targetValue', 'DECIMAL(14,2) DEFAULT 0'],
        ['crm_teams', 'lastAssignedUserId', 'VARCHAR(80) NULL'],
        ['enquiry_activities', 'ownershipSnapshotJson', 'LONGTEXT NULL'],
        ['enquiry_activities', 'completedAt', 'VARCHAR(40) NULL'],
        ['enquiry_activities', 'dueAt', 'VARCHAR(40) NULL'],
        ['enquiry_activities', 'reminderAt', 'VARCHAR(40) NULL'],
        ['enquiry_activities', 'attachmentJson', 'LONGTEXT NULL'],
        ['crm_followups', 'outcome', 'TEXT NULL'],
        ['enquiry_activities', 'visibility', "VARCHAR(30) DEFAULT 'team'"],
        ['enquiry_activities', 'parentId', 'VARCHAR(80) NULL'],
        ['enquiry_activities', 'updatedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'confirmationStatus', "VARCHAR(50) DEFAULT 'scheduled'"],
        ['pt_sessions', 'clientNotifiedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'clientConfirmedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'clientDisputedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'disputeReason', 'TEXT NULL'],
        ['pt_sessions', 'trainerOutcome', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'outcomeNotes', 'TEXT NULL'],
        ['pt_sessions', 'completionConfirmedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'completedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'completedBy', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'reminderCount', 'INT DEFAULT 0'],
        ['pt_sessions', 'confirmationDeadline', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'escalatedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'escalationReason', 'TEXT NULL'],
        ['pt_sessions', 'cancelledBy', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'cancelReason', 'TEXT NULL'],
        ['pt_sessions', 'rescheduleOf', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'rescheduledTo', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'managerVerifiedBy', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'managerVerifiedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'releaseStatus', "VARCHAR(40) DEFAULT 'held'"],
        ['pt_sessions', 'updatedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'trainerArrivedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'originalTrainerId', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'substitutedBy', 'VARCHAR(80) NULL'],
        ['pt_sessions', 'substitutedAt', 'VARCHAR(40) NULL'],
        ['pt_sessions', 'substitutionReason', 'TEXT NULL'],
        ['pt_sessions', 'clientInvoiceId', 'VARCHAR(80) NULL'],
        ['pt_client_invoices', 'cancelledAt', 'VARCHAR(40) NULL'],
        ['pt_client_invoices', 'cancelledBy', 'VARCHAR(80) NULL'],
        ['pt_client_invoices', 'cancelReason', 'TEXT NULL'],
        ['students', 'membershipStatus', 'VARCHAR(20) NULL'],
        ['students', 'membershipStartsAt', 'VARCHAR(40) NULL'],
        ['students', 'freezeFrom', 'VARCHAR(20) NULL'],
        ['students', 'freezeUntil', 'VARCHAR(20) NULL'],
        ['students', 'accessBranchIdsJson', 'TEXT NULL'],
        ['attendance', 'checkOutAt', 'VARCHAR(40) NULL'],
        ['attendance', 'checkOutBy', 'VARCHAR(80) NULL'],
        ['attendance', 'accessMethod', 'VARCHAR(20) NULL'],
        ['attendance', 'accessOverrideBy', 'VARCHAR(80) NULL'],
        ['attendance', 'accessOverrideReason', 'TEXT NULL'],
        ['payment_orders', 'transferDate', 'VARCHAR(20) NULL'],
        ['customer_invoices', 'priceMode', "VARCHAR(12) DEFAULT 'exclusive'"],
        ['customer_invoices', 'supplierAddress', 'TEXT NULL'],
        ['pt_client_invoices', 'supplierAddress', 'TEXT NULL'],
        ['branches', 'legalEntityName', 'VARCHAR(180) NULL'],
        ['branches', 'registeredAddress', 'TEXT NULL'],
        ['branches', 'invoiceAddress', 'TEXT NULL'],
        ['custom_roles', 'description', 'TEXT NULL'],
        ['custom_roles', 'permissionsJson', 'LONGTEXT NULL'],
        ['custom_roles', 'branchScopeJson', 'LONGTEXT NULL'],
        ['custom_roles', 'tenantScope', "VARCHAR(30) DEFAULT 'tenant'"],
        ['custom_roles', 'dataVisibility', "VARCHAR(40) DEFAULT 'assigned'"],
        ['custom_roles', 'version', 'INT DEFAULT 1'],
        ['custom_roles', 'createdByName', 'VARCHAR(160) NULL'],
        ['custom_roles', 'updatedBy', 'VARCHAR(120) NULL'],
        ['custom_roles', 'activatedAt', 'VARCHAR(40) NULL'],
        ['custom_roles', 'deactivatedAt', 'VARCHAR(40) NULL'],
        ['custom_roles', 'deletedAt', 'VARCHAR(40) NULL'],
        ['sessions', 'sessionHash', 'VARCHAR(80) NULL'],
        ['sessions', 'authMethod', "VARCHAR(40) DEFAULT 'password'"],
        ['sessions', 'loginAt', 'VARCHAR(40) NULL'],
        ['sessions', 'lastSeenAt', 'VARCHAR(40) NULL'],
        ['sessions', 'logoutAt', 'VARCHAR(40) NULL'],
        ['sessions', 'revokedAt', 'VARCHAR(40) NULL'],
        ['sessions', 'revokedReason', 'VARCHAR(120) NULL'],
        ['sessions', 'ipLocation', 'VARCHAR(120) NULL'],
        ['sessions', 'browser', 'VARCHAR(80) NULL'],
        ['sessions', 'os', 'VARCHAR(80) NULL'],
        ['sessions', 'deviceClass', 'VARCHAR(40) NULL'],
        ['sessions', 'geoVerified', 'TINYINT(1) DEFAULT 0'],
        ['users', 'lastLoginIp', 'VARCHAR(80) NULL'],
        ['users', 'lastLoginDevice', 'VARCHAR(200) NULL'],
        ['users', 'lastLoginGeoVerified', 'TINYINT(1) DEFAULT 0'],
        ['staff_salaries', 'periodId', 'VARCHAR(80) NULL'],
        ['staff_salaries', 'payslipId', 'VARCHAR(80) NULL'],
        ['institutions', 'disabledFeaturesJson', 'LONGTEXT NULL'],
        ['branches', 'disabledFeaturesJson', 'LONGTEXT NULL'],
        ['training_batches', 'description', 'TEXT NULL'],
        ['training_batches', 'updatedBy', 'VARCHAR(80) NULL'],
        ['batch_members', 'removedAt', 'VARCHAR(40) NULL'],
        ['batch_members', 'removedBy', 'VARCHAR(80) NULL'],
        ['batch_members', 'removalReason', 'TEXT NULL'],
        ['batch_members', 'updatedAt', 'VARCHAR(40) NULL'],
    ];
    $cache = [];
    foreach ($columns as [$table, $col, $def]) {
        if (!isset($cache[$table])) {
            $cache[$table] = function_exists('getTableColumns') ? getTableColumns($pdo, $table, $driver) : [];
            if (empty($cache[$table])) continue;
        }
        if (in_array(strtolower($col), $cache[$table], true)) continue;
        $colDef = $driver === 'sqlite' ? preg_replace('/DECIMAL\([^)]+\)/i', 'REAL', $def) : $def;
        try {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$colDef}");
            $cache[$table][] = strtolower($col);
        } catch (Throwable $e) {
            if (!preg_match('/duplicate column|already exists/i', $e->getMessage())) {
                error_log("[Enterprise Migration {$table}.{$col}] " . $e->getMessage());
            }
        }
    }
}

/**
 * MySQL installations created before coordinates had their own type stored latitude and longitude
 * as DECIMAL(14,2) (about 1 km). Widening keeps every stored value; already-truncated work locations
 * still have to be re-entered by the organisation.
 */
function oxyfitWidenGeoCoordinateColumns(PDO $pdo): void {
    try {
        $st = $pdo->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('geo_locations', 'geo_validation_log') AND COLUMN_NAME IN ('latitude', 'longitude') AND NUMERIC_SCALE < 7");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $table = $c['TABLE_NAME'] === 'geo_locations' ? 'geo_locations' : 'geo_validation_log';
            $col = $c['COLUMN_NAME'] === 'latitude' ? 'latitude' : 'longitude';
            $null = $table === 'geo_locations' ? 'DEFAULT 0' : 'NULL';
            $pdo->exec("ALTER TABLE `{$table}` MODIFY `{$col}` DECIMAL(10,7) {$null}");
        }
    } catch (Throwable $e) {
        error_log('[Enterprise Schema] geo coordinate columns: ' . $e->getMessage());
    }
}

/**
 * Three category identifiers were renamed (cricket_academy, sports_academy, swimming_training). Stored
 * values are rewritten to the canonical identifier once, and each tenant's rename is recorded in
 * tenant_category_history. The old identifiers remain accepted as aliases.
 */
function oxyfitCanonicaliseCategoryIds(PDO $pdo): void {
    $renames = ['cricket_academy' => 'cricket_sports', 'sports_academy' => 'football_basketball', 'swimming_training' => 'swimming'];
    try {
        $sel = $pdo->prepare("SELECT id FROM institutions WHERE businessCategory = ?");
        $upd = $pdo->prepare("UPDATE institutions SET businessCategory = ? WHERE id = ? AND businessCategory = ?");
        $hist = $pdo->prepare("INSERT INTO tenant_category_history (id, institutionId, fromCategory, toCategory, reason, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, 'identifier_rename', 'system', 'System migration', ?)");
        foreach ($renames as $old => $new) {
            $sel->execute([$old]);
            foreach ($sel->fetchAll(PDO::FETCH_COLUMN) as $instId) {
                $upd->execute([$new, $instId, $old]);
                if ($upd->rowCount() > 0) $hist->execute(['tch_' . bin2hex(random_bytes(8)), $instId, $old, $new, gmdate('c')]);
            }
            $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = 'businessCategory' AND `value` = ?")->execute([$new, $old]);
        }
    } catch (Throwable $e) {
        error_log('[Category identifiers] ' . $e->getMessage());
    }
}

function oxyfitEnterpriseMigrate(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    foreach (oxyfitEnterpriseTableDdl($driver) as $ddl) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e) {
            error_log('[Enterprise Schema] ' . $e->getMessage());
        }
    }
    oxyfitEnterpriseEnsureColumns($pdo, $driver);
    if ($driver === 'mysql') oxyfitWidenGeoCoordinateColumns($pdo);
    oxyfitSeedLifecycleAutomations($pdo);
    oxyfitSeedRoleTemplates($pdo);
    require_once __DIR__ . '/alerting_schema.php';
    oxyfitAlertingMigrate($pdo);
    try {
        require_once __DIR__ . '/security_policy.php';
        oxyfitSecurityPolicyRunMigrations($pdo);
    } catch (Throwable $e) {
        error_log('[Security Policy Baseline] ' . $e->getMessage());
    }

    oxyfitCanonicaliseCategoryIds($pdo);

    // Existing leads keep their already-issued human-readable code as their lead code.
    try {
        $pdo->exec("UPDATE enquiries SET leadCode = enquiryId WHERE (leadCode IS NULL OR leadCode = '') AND enquiryId IS NOT NULL AND enquiryId <> ''");
        $pdo->exec("UPDATE enquiries SET pipelineKey = 'default' WHERE pipelineKey IS NULL OR pipelineKey = ''");
    } catch (Throwable $e) {
        error_log('[Enterprise Lead Code Backfill] ' . $e->getMessage());
    }

    foreach (oxyfitEnterpriseIndexes($driver) as $name => $spec) {
        [$table, $cols] = [$spec[0], $spec[1]];
        $unique = !empty($spec[2]);
        try {
            if ($driver === 'mysql') {
                $chk = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = ?");
                $chk->execute([$name]);
                if ($chk->fetch(PDO::FETCH_ASSOC)) continue;
                $colSql = '`' . implode('`, `', $cols) . '`';
                $pdo->exec("ALTER TABLE `{$table}` ADD " . ($unique ? 'UNIQUE ' : '') . "INDEX `{$name}` ({$colSql})");
            } else {
                $colSql = implode(', ', $cols);
                $pdo->exec("CREATE " . ($unique ? 'UNIQUE ' : '') . "INDEX IF NOT EXISTS {$name} ON {$table} ({$colSql})");
            }
        } catch (Throwable $e) {
            // Existing duplicate data can block a unique index on upgraded installs; keep non-fatal.
            if (!preg_match('/already exists|duplicate key name/i', $e->getMessage())) {
                error_log("[Enterprise Index {$name}] " . $e->getMessage());
            }
        }
    }

    // Seed extended permission keys onto existing role policies without removing anything.
    try {
        $defaults = [
            'crm_teams' => ['admin' => ['view','create','edit','delete','manage'], 'global_manager' => ['view','create','edit','manage'], 'branch_manager' => ['view','manage']],
            'crm_handover' => ['admin' => ['view','create','approve','manage'], 'global_manager' => ['view','create','approve','manage'], 'branch_manager' => ['view','create','approve']],
            'crm_automation' => ['admin' => ['view','create','edit','delete','manage'], 'global_manager' => ['view','create','edit','delete','manage']],
            'crm_reports' => ['admin' => ['view','export'], 'global_manager' => ['view','export'], 'branch_manager' => ['view','export']],
            'geolocation' => ['admin' => ['view','create','edit','delete','manage','approve','override'], 'global_manager' => ['view','create','edit','manage','override'], 'branch_manager' => ['view','create','edit','override']],
            'payroll' => ['admin' => ['view','view_financial','create','edit','approve','reject','export','print','manage'], 'global_manager' => ['view','view_financial','create','edit','approve','reject','export','print']],
            'payslips' => ['admin' => ['view','view_financial','create','download','print','export','manage'], 'global_manager' => ['view','view_financial','download','print','export'], 'branch_manager' => ['view','view_financial','download','print']],
            'pt_finance' => ['admin' => ['view','view_financial','create','edit','approve','reject','export','print','manage'], 'global_manager' => ['view','view_financial','create','edit','approve','reject','export','print']],
            'pt_settlements' => ['admin' => ['view','view_financial','create','edit','approve','reject','export','print','manage'], 'global_manager' => ['view','view_financial','create','edit','approve','reject','export','print']],
            'customer_invoices' => ['admin' => ['view','view_financial','create','edit','approve','reject','export','print','download','manage'], 'global_manager' => ['view','view_financial','create','edit','approve','reject','export','print','download'], 'branch_manager' => ['view','view_financial','create','export','print','download']],
            'custom_roles' => ['admin' => ['view','create','edit','delete','assign','manage'], 'global_manager' => ['view']],
            'enterprise_audit' => ['admin' => ['view','export','configure'], 'global_manager' => ['view','export']],
            'inventory' => ['admin' => ['view','create','edit','delete','export','manage'], 'global_manager' => ['view','create','edit','export','manage'], 'branch_manager' => ['view','create','edit','export'], 'front_desk' => ['view','create']],
            'coupons' => ['admin' => ['view','create','edit','delete','export','manage'], 'global_manager' => ['view','create','edit','delete','export'], 'branch_manager' => ['view','create','edit','export'], 'front_desk' => ['view','create']],
        ];
        $startedOwnTx = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedOwnTx = true;
        }
        foreach ($defaults as $module => $roleMap) {
            foreach ($roleMap as $role => $actions) {
                $stmt = $pdo->prepare("SELECT id, permissionsJson FROM rbac_policies WHERE institutionId = 'global' AND role = ? LIMIT 1");
                $stmt->execute([$role]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) continue;
                $perms = json_decode((string)$row['permissionsJson'], true);
                if (!is_array($perms)) continue;
                $existing = isset($perms[$module]) && is_array($perms[$module]) ? $perms[$module] : [];
                // Only seed when the module is absent entirely; never override tenant customisation.
                if (array_key_exists($module, $perms)) continue;
                $perms[$module] = $actions;
                $pdo->prepare("UPDATE rbac_policies SET permissionsJson = ?, updatedBy = 'system', updatedAt = ? WHERE id = ?")
                    ->execute([json_encode($perms), date('c'), $row['id']]);
            }
        }
        // Also keep config matrix in sync for installs that read it as fallback.
        $cfg = $pdo->prepare("SELECT `value` FROM config WHERE `key` = 'rbac_granular_matrix' LIMIT 1");
        $cfg->execute();
        $matrix = json_decode((string)$cfg->fetchColumn(), true);
        if (is_array($matrix)) {
            $changed = false;
            foreach ($defaults as $module => $roleMap) {
                foreach ($roleMap as $role => $actions) {
                    if (!isset($matrix[$role]) || !is_array($matrix[$role])) continue;
                    if (array_key_exists($module, $matrix[$role])) continue;
                    $matrix[$role][$module] = $actions;
                    $changed = true;
                }
            }
            if ($changed) {
                $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = 'rbac_granular_matrix'")
                    ->execute([json_encode($matrix)]);
            }
        }
        if ($startedOwnTx && $pdo->inTransaction()) $pdo->commit();
    } catch (Throwable $e) {
        if (!empty($startedOwnTx) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[Enterprise RBAC Seed] ' . $e->getMessage());
    }

    // Default retention policy row (one per institution lazily created by audit routes).
    try {
        $pdo->prepare("INSERT OR IGNORE INTO pt_workflow_settings (id, institutionId) VALUES ('pt_wf_default', 'inst_default')")->execute();
    } catch (Throwable $e) {
        try {
            $pdo->prepare("INSERT IGNORE INTO pt_workflow_settings (id, institutionId) VALUES ('pt_wf_default', 'inst_default')")->execute();
        } catch (Throwable $e2) {}
    }
}


/**
 * Job-specific roles every gym needs, provided as editable custom roles on top of the six standard
 * roles. Each is clamped to its base role's ceiling and added per organisation only when missing,
 * so an organisation's edits or deactivation are never overwritten.
 */
function oxyfitRoleTemplates(): array {
    return [
        'custom_sales_manager' => ['Sales Manager', 'Leads a sales team: all team leads, handovers, CRM reports and geo exceptions.', 'branch_manager', 'team', [
            'dashboard' => ['view'], 'enquiries' => ['view', 'create', 'edit', 'approve', 'reject', 'export'],
            'crm_teams' => ['view', 'manage'], 'crm_handover' => ['view', 'create', 'approve'], 'crm_reports' => ['view', 'export'],
            'students' => ['view'], 'members' => ['view'], 'coupons' => ['view'], 'reports' => ['view'], 'geolocation' => ['view', 'override'],
        ]],
        'custom_sales_executive' => ['Sales Executive', 'Works own leads and follow-ups, registers new members; can be location-restricted.', 'front_desk', 'assigned', [
            'dashboard' => ['view'], 'enquiries' => ['view', 'create', 'edit'], 'students' => ['view', 'create'], 'members' => ['view', 'create'],
            'coupons' => ['view'], 'communications' => ['view', 'create'],
        ]],
        'custom_trainer' => ['Trainer', 'Runs PT sessions and classes for assigned members; records attendance and progress.', 'staff', 'assigned', [
            'dashboard' => ['view'], 'students' => ['view'], 'members' => ['view'], 'attendance' => ['view', 'create'], 'schedules' => ['view'],
            'batches' => ['view'], 'pt' => ['view', 'create', 'edit'], 'bmi' => ['view', 'create', 'edit'], 'support' => ['view', 'create'],
        ]],
        'custom_fitness_coach' => ['Fitness Coach', 'Guides members on fitness and body composition; views PT plans without managing sessions.', 'staff', 'assigned', [
            'dashboard' => ['view'], 'students' => ['view'], 'members' => ['view'], 'bmi' => ['view', 'create', 'edit'], 'pt' => ['view'],
            'schedules' => ['view'], 'support' => ['view', 'create'],
        ]],
        'custom_accounts_finance' => ['Accounts and Finance', 'Payments, invoices, expenses, ledger, payroll and trainer settlements; no member or CRM editing.', 'global_manager', 'branch', [
            'dashboard' => ['view'], 'financials' => ['view', 'view_income', 'create', 'edit', 'approve', 'export', 'verify'],
            'expenses' => ['view', 'create', 'edit', 'approve', 'reject', 'export'], 'ledger' => ['view', 'export'],
            'payroll' => ['view', 'view_financial', 'create', 'edit', 'export', 'print'], 'payslips' => ['view', 'view_financial', 'download', 'print', 'export'],
            'pt_finance' => ['view', 'view_financial', 'export', 'print'], 'pt_settlements' => ['view', 'view_financial', 'approve', 'export', 'print'],
            'customer_invoices' => ['view', 'view_financial', 'create', 'edit', 'export', 'print', 'download'],
            'coupons' => ['view'], 'reports' => ['view', 'export'], 'students' => ['view'], 'members' => ['view'],
        ]],
    ];
}

function oxyfitSeedRoleTemplates(PDO $pdo, ?string $onlyInstitution = null): void {
    try {
        $insts = $onlyInstitution !== null ? [$onlyInstitution] : ($pdo->query("SELECT id FROM institutions")->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($onlyInstitution === null && !in_array('inst_default', $insts, true)) $insts[] = 'inst_default';
        $global = function_exists('getGlobalRbacMatrix') ? getGlobalRbacMatrix($pdo) : [];
        $has = $pdo->prepare("SELECT COUNT(*) FROM custom_roles WHERE institutionId = ? AND roleKey = ?");
        $ins = $pdo->prepare("INSERT INTO custom_roles (id, institutionId, roleKey, label, description, baseRole, permissionsJson, branchScopeJson, tenantScope, dataVisibility, version, status, createdBy, createdByName, createdAt, updatedAt, activatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, '[]', 'tenant', ?, 1, 'active', 'system', 'System template', ?, ?, ?)");
        $now = date('c');
        foreach ($insts as $inst) {
            foreach (oxyfitRoleTemplates() as $key => [$label, $desc, $base, $visibility, $perms]) {
                $has->execute([$inst, $key]);
                if ((int)$has->fetchColumn() > 0) continue;
                if (!empty($global[$base]) && function_exists('clampTenantRolePermissions')) $perms = clampTenantRolePermissions($perms, $global[$base]);
                $id = 'cr_tpl_' . substr($key, 7) . ($inst === 'inst_default' ? '' : '_' . substr(hash('sha1', $inst), 0, 8));
                $ins->execute([$id, $inst, $key, $label, $desc, $base, json_encode($perms), $visibility, $now, $now, $now]);
            }
        }
    } catch (Throwable $e) {
        error_log('[Role Templates] ' . $e->getMessage());
    }
}

/**
 * Templates and (inactive) workflows for member lifecycle messaging. Added per organisation only when
 * missing, so tenant edits are never overwritten and nothing starts sending until an admin enables it.
 */
function oxyfitSeedLifecycleAutomations(PDO $pdo): void {
    $templates = [
        ['membership_expiry_reminder', 'Membership Expiry Reminder', 'Your membership expires on {expiryDate} - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>Your {membershipPlan} membership at {branchName} expires on <strong>{expiryDate}</strong>. Our team will contact you about renewal, or you can renew at the front desk.</p>', "Hi {studentName}, your {membershipPlan} membership at {institutionName} ({branchName}) expires on {expiryDate}. Reply or visit us to renew. Reply STOP to opt out."],
        ['membership_renewed', 'Membership Renewal Confirmation', 'Membership renewed until {expiryDate} - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>Thank you for renewing. Your membership is now valid until <strong>{expiryDate}</strong>.</p>', "Hi {studentName}, thank you for renewing with {institutionName}. Your membership is valid until {expiryDate}."],
        ['birthday_greeting', 'Birthday Greeting', 'Happy birthday from {institutionName}!', '<p>Dear <strong>{studentName}</strong>,</p><p>Everyone at {branchName} wishes you a very happy birthday!</p>', "Happy birthday {studentName}! Best wishes from everyone at {institutionName}. Reply STOP to opt out."],
        ['pt_session_reminder', 'PT Session Reminder', 'Reminder: {examDetails}', '<p>Dear <strong>{studentName}</strong>,</p><p>Reminder: {examDetails} at {branchName}.</p>', "Reminder from {institutionName}: {examDetails}. Reply STOP to opt out."],
        ['workout_reminder', 'Workout Reminder', 'Keep up your training - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>We have not seen you at {branchName} for a few days. Your plan is ready: {examDetails}.</p>', "Hi {studentName}, we miss you at {branchName}! {examDetails}. Reply STOP to opt out."],
        ['feedback_request', 'PT Feedback Request', 'How was your session? - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>Please rate your recent {examDetails} in the member portal.</p>', "Hi {studentName}, how was your {examDetails}? Please rate it in the member portal. Reply STOP to opt out."],
        ['satisfaction_survey', 'Member Satisfaction Survey', 'Tell us about your first month - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>You have been with {branchName} for a month. We would value your feedback.</p>', "Hi {studentName}, you have been with {institutionName} for a month. Tell us how we are doing! Reply STOP to opt out."],
        ['enquiry_received', 'New Enquiry Acknowledgement', 'Thank you for your enquiry - {institutionName}', '<p>Dear <strong>{studentName}</strong>,</p><p>Thank you for your interest in {branchName}. A member of our team will contact you shortly.</p>', "Hi {studentName}, thank you for contacting {institutionName} ({branchName}). Our team will reach out shortly."],
        ['fee_due_reminder', 'Payment Due Reminder', 'Payment due today: {paymentAmount} - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>Your payment of <strong>{paymentAmount}</strong> for {studentName} is due today.</p>', "Reminder from {institutionName}: payment of {paymentAmount} for {studentName} is due today."],
    ];
    $workflows = [
        ['membership_expiry_reminder', 'Membership Expiry Reminder (7 days before)', 'membership', '0 9 * * *', 7, 'membership_expiry_reminder', 'whatsapp'],
        ['membership_renewed', 'Membership Renewal Confirmation', 'membership', 'immediate', 0, 'membership_renewed', 'both'],
        ['birthday_greeting', 'Birthday Greeting', 'engagement', '0 9 * * *', 0, 'birthday_greeting', 'both'],
        ['pt_session_reminder', 'PT Session Reminder (day before)', 'pt', '0 18 * * *', 0, 'pt_session_reminder', 'whatsapp'],
        ['workout_reminder', 'Workout Reminder (3 days without a visit)', 'engagement', '0 10 * * *', 3, 'workout_reminder', 'whatsapp'],
        ['feedback_request', 'PT Feedback Request (day after)', 'engagement', '0 11 * * *', 0, 'feedback_request', 'both'],
        ['satisfaction_survey', 'Satisfaction Survey (30 days after joining)', 'engagement', '0 11 * * *', 30, 'satisfaction_survey', 'email'],
        ['enquiry_received', 'New Enquiry Acknowledgement', 'crm', 'immediate', 0, 'enquiry_received', 'both'],
        ['fee_on_due', 'Payment Due Reminder', 'fee_collection', '0 9 * * *', 30, 'fee_due_reminder', 'both'],
    ];
    try {
        $insts = $pdo->query("SELECT id FROM institutions")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (!in_array('inst_default', $insts, true)) $insts[] = 'inst_default';
        $now = date('c');
        $vars = json_encode(['studentName', 'parentName', 'branchName', 'institutionName', 'membershipPlan', 'expiryDate', 'paymentAmount', 'examDetails', 'trainerName']);
        $hasT = $pdo->prepare("SELECT COUNT(*) FROM message_templates WHERE institutionId = ? AND code = ?");
        $insT = $pdo->prepare("INSERT INTO message_templates (id, institutionId, code, name, channel, whatsappTemplateName, subject, emailBodyHtml, whatsappBodyText, variablesJson, isActive, updatedBy, updatedAt) VALUES (?, ?, ?, ?, 'both', '', ?, ?, ?, ?, 1, 'system', ?)");
        $hasW = $pdo->prepare("SELECT COUNT(*) FROM automation_workflows WHERE institutionId = ? AND triggerEvent = ?");
        $insW = $pdo->prepare("INSERT INTO automation_workflows (id, institutionId, branchId, name, category, triggerEvent, scheduleCron, delayMinutes, offsetDays, templateCode, channel, targetAudience, isActive, maxRetries, createdBy, createdAt, updatedAt) VALUES (?, ?, 'all', ?, ?, ?, ?, 0, ?, ?, ?, 'member', 0, 3, 'system', ?, ?)");
        foreach ($insts as $inst) {
            $suffix = $inst === 'inst_default' ? '' : '_' . substr(hash('sha1', $inst), 0, 8);
            foreach ($templates as $t) {
                $hasT->execute([$inst, $t[0]]);
                if ((int)$hasT->fetchColumn() === 0) $insT->execute(['mt_' . $t[0] . $suffix, $inst, $t[0], $t[1], $t[2], $t[3], $t[4], $vars, $now]);
            }
            foreach ($workflows as $w) {
                $hasW->execute([$inst, $w[0]]);
                if ((int)$hasW->fetchColumn() === 0) $insW->execute(['wf_' . $w[0] . $suffix, $inst, $w[1], $w[2], $w[0], $w[3], $w[4], $w[5], $w[6], $now, $now]);
            }
        }
    } catch (Throwable $e) {
        error_log('[Lifecycle automation seed] ' . $e->getMessage());
    }
}

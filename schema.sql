-- OxyFit Multi-Tenant SaaS Database Schema
-- Compatible with MySQL 5.7+ / MariaDB 10.2+ / Shared Hosting (cPanel / Hostinger)

CREATE TABLE IF NOT EXISTS `config` (
  `key` VARCHAR(100) NOT NULL PRIMARY KEY,
  `value` LONGTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `institutions` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `name` VARCHAR(180) NOT NULL,
  `code` VARCHAR(50) NOT NULL UNIQUE,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `address` TEXT NULL,
  `city` VARCHAR(100) NULL,
  `state` VARCHAR(100) NULL,
  `logoUrl` LONGTEXT NULL,
  `primaryColor` VARCHAR(20) DEFAULT '#DA092D',
  `plan` VARCHAR(50) DEFAULT 'enterprise',
  `maxBranches` INT DEFAULT 50,
  `maxStudents` INT DEFAULT 10000,
  `appTitle` VARCHAR(150) NULL,
  `appSubtitle` VARCHAR(200) NULL,
  `receiptHeader` VARCHAR(200) NULL,
  `receiptFooter` TEXT NULL,
  `whatsappSignature` VARCHAR(180) NULL,
  `beltExamEnabled` TINYINT(1) DEFAULT 0,
  `notificationPrefsJson` LONGTEXT NULL,
  `bankName` VARCHAR(150) NULL,
  `bankAccountName` VARCHAR(150) NULL,
  `bankAccountNumber` VARCHAR(100) NULL,
  `bankIfsc` VARCHAR(50) NULL,
  `upiId` VARCHAR(150) NULL,
  `paymentInstructions` TEXT NULL,
  `upiPayeeName` VARCHAR(150) NULL,
  `upiBrandName` VARCHAR(150) NULL,
  `upiLogoUrl` LONGTEXT NULL,
  `upiBranchLabel` VARCHAR(150) NULL,
  `upiEnabled` TINYINT(1) DEFAULT 1,
  `bankTransferEnabled` TINYINT(1) DEFAULT 1,
  `netBankingEnabled` TINYINT(1) DEFAULT 1,
  `businessCategory` VARCHAR(50) DEFAULT 'martial_arts',
  `terminologyJson` LONGTEXT NULL,
  `enabledModulesJson` LONGTEXT NULL,
  `currency` VARCHAR(10) DEFAULT 'INR',
  `timezone` VARCHAR(64) DEFAULT 'Asia/Kolkata',
  `locale` VARCHAR(20) DEFAULT 'en-IN',
  `loginBackgroundUrl` LONGTEXT NULL,
  `domain` VARCHAR(255) NULL,
  `faviconUrl` LONGTEXT NULL,
  `appIcon` LONGTEXT NULL,
  `brandingConfigJson` LONGTEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `branches` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `name` VARCHAR(150) NOT NULL,
  `code` VARCHAR(50) NOT NULL,
  `city` VARCHAR(100) NULL,
  `state` VARCHAR(100) NULL,
  `address` TEXT NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `logoUrl` LONGTEXT NULL,
  `accentColor` VARCHAR(20) DEFAULT '#DA092D',
  `serialCode` VARCHAR(20) NULL,
  `isDefault` TINYINT(1) DEFAULT 0,
  `sortOrder` INT DEFAULT 1,
  `managerUserId` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_branches_inst` (`institutionId`),
  UNIQUE KEY `uniq_branch_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `users` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `username` VARCHAR(100) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `role` VARCHAR(50) NOT NULL DEFAULT 'front_desk',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `branchIdsJson` LONGTEXT NULL,
  `designation` VARCHAR(100) NULL,
  `department` VARCHAR(100) NULL,
  `joiningDate` VARCHAR(50) NULL,
  `avatar` LONGTEXT NULL,
  `status` VARCHAR(50) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  `lastLoginAt` VARCHAR(100) NULL,
  `permissions` LONGTEXT NULL,
  `userPermissionsJson` LONGTEXT NULL,
  `isSystemReserved` TINYINT(1) DEFAULT 0,
  `mustChangePassword` TINYINT(1) DEFAULT 0,
  `passwordChangedAt` VARCHAR(100) NULL,
  `monthlySalary` DECIMAL(10, 2) DEFAULT 0.00,
  `staffId` VARCHAR(50) NULL,
  `retiredAt` VARCHAR(100) NULL,
  `retiredBy` VARCHAR(100) NULL,
  `linkedStudentId` VARCHAR(50) NULL,
  `approvalStatus` VARCHAR(30) DEFAULT 'approved',
  `signupSource` VARCHAR(30) NULL,
  `approvedBy` VARCHAR(100) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `rejectedBy` VARCHAR(100) NULL,
  `rejectedAt` VARCHAR(100) NULL,
  `rejectionReason` TEXT NULL,
  `failedLoginCount` INT DEFAULT 0,
  `lockedUntil` VARCHAR(100) NULL,
  `mfaSecret` VARCHAR(120) NULL,
  `mfaEnabled` TINYINT(1) DEFAULT 0,
  `mfaEnabledAt` VARCHAR(100) NULL,
  INDEX `idx_users_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_users_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_branches` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL,
  `createdAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_user_branch` (`userId`, `branchId`),
  INDEX `idx_ub_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `students` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `studentId` VARCHAR(50) NOT NULL UNIQUE,
  `name` VARCHAR(150) NOT NULL,
  `firstName` VARCHAR(100) NULL,
  `middleName` VARCHAR(100) NULL,
  `lastName` VARCHAR(100) NULL,
  `gender` VARCHAR(20) DEFAULT 'Male',
  `dob` VARCHAR(50) NULL,
  `bloodGroup` VARCHAR(20) NULL,
  `belt` VARCHAR(50) DEFAULT 'White Belt',
  `parentName` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `emergName` VARCHAR(150) NULL,
  `emergPhone` VARCHAR(50) NULL,
  `emergRelation` VARCHAR(100) DEFAULT 'Parent / Guardian',
  `address` TEXT NULL,
  `city` VARCHAR(100) DEFAULT 'Jaipur',
  `state` VARCHAR(100) DEFAULT 'Rajasthan',
  `pincode` VARCHAR(20) NULL,
  `govIdType` VARCHAR(50) DEFAULT 'Aadhaar Card',
  `govIdNumber` VARCHAR(100) NULL,
  `avatar` LONGTEXT NULL,
  `documentsJson` LONGTEXT NULL,
  `accountStatus` VARCHAR(50) DEFAULT 'active',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `joinDate` VARCHAR(50) NULL,
  `matHours` INT DEFAULT 0,
  `monthlyFee` DECIMAL(10, 2) DEFAULT 2500.00,
  `dueAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `feeStatus` VARCHAR(50) DEFAULT 'current',
  `lastPaymentDate` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  `medicalNotes` TEXT NULL,
  `notes` TEXT NULL,
  `membershipPlan` VARCHAR(50) DEFAULT 'Monthly',
  `admissionRef` VARCHAR(50) NULL,
  INDEX `idx_students_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_students_status` (`accountStatus`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `attendance` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `date` VARCHAR(50) NOT NULL,
  `studentId` VARCHAR(50) NOT NULL,
  `studentName` VARCHAR(150) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `time` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `checkInBy` VARCHAR(100) NULL,
  `checkInAt` VARCHAR(100) NULL,
  `correctedBy` VARCHAR(100) NULL,
  `correctionReason` TEXT NULL,
  `notes` TEXT NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_att_student_date` (`institutionId`, `studentId`, `date`),
  INDEX `idx_att_date` (`date`),
  INDEX `idx_att_student` (`studentId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `staff_attendance` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `staffId` VARCHAR(50) NOT NULL,
  `userId` VARCHAR(50) NULL,
  `staffName` VARCHAR(150) NULL,
  `date` VARCHAR(50) NOT NULL,
  `time` VARCHAR(50) NULL,
  `checkInAt` VARCHAR(100) NULL,
  `checkOutAt` VARCHAR(100) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `notes` TEXT NULL,
  `markedBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_staff_att_date` (`institutionId`, `staffId`, `date`),
  INDEX `idx_staff_att_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `financials` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `invoiceId` VARCHAR(50) NOT NULL,
  `date` VARCHAR(50) NULL,
  `studentId` VARCHAR(50) NULL,
  `studentName` VARCHAR(150) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `feeType` VARCHAR(50) DEFAULT 'tuition',
  `category` VARCHAR(100) DEFAULT 'Tuition Fee',
  `amount` DECIMAL(10, 2) DEFAULT 0.00,
  `discount` DECIMAL(10, 2) DEFAULT 0.00,
  `finalPaid` DECIMAL(10, 2) DEFAULT 0.00,
  `paymentMethod` VARCHAR(100) DEFAULT 'Cash',
  `transactionRef` VARCHAR(100) NULL,
  `referenceKey` VARCHAR(100) NULL UNIQUE,
  `notes` TEXT NULL,
  `status` VARCHAR(50) DEFAULT 'PAID',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `origAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `dueDate` VARCHAR(50) NULL,
  INDEX `idx_fin_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_fin_student` (`studentId`),
  INDEX `idx_fin_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `vendors` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(100) DEFAULT 'General',
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `gstNumber` VARCHAR(50) NULL,
  `address` TEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_vendors_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `expenses` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `expenseId` VARCHAR(50) NOT NULL,
  `date` VARCHAR(50) NULL,
  `category` VARCHAR(100) DEFAULT 'Equipment',
  `vendorId` VARCHAR(50) NULL,
  `vendor` VARCHAR(150) NULL,
  `description` TEXT NULL,
  `amount` DECIMAL(10, 2) DEFAULT 0.00,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `receiptData` LONGTEXT NULL,
  `approvalStatus` VARCHAR(50) DEFAULT 'approved',
  `approvedBy` VARCHAR(100) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `status` VARCHAR(50) DEFAULT 'paid',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_exp_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_exp_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `staff_salaries` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `invoiceId` VARCHAR(50) NOT NULL,
  `staffId` VARCHAR(50) NULL,
  `staffName` VARCHAR(150) NULL,
  `role` VARCHAR(50) DEFAULT 'Staff',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `month` VARCHAR(50) NULL,
  `baseSalary` DECIMAL(10, 2) DEFAULT 0.00,
  `bonus` DECIMAL(10, 2) DEFAULT 0.00,
  `deductions` DECIMAL(10, 2) DEFAULT 0.00,
  `paidAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `paymentDate` VARCHAR(50) NULL,
  `paymentMethod` VARCHAR(100) DEFAULT 'Bank Transfer',
  `status` VARCHAR(50) DEFAULT 'PAID',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_sal_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `financial_ledger` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `entryNo` VARCHAR(60) NOT NULL UNIQUE,
  `txnDate` VARCHAR(50) NOT NULL,
  `entryType` VARCHAR(20) NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `sourceType` VARCHAR(50) NOT NULL,
  `sourceId` VARCHAR(60) NULL,
  `referenceKey` VARCHAR(120) NULL UNIQUE,
  `description` TEXT NULL,
  `partyName` VARCHAR(150) NULL,
  `paymentMethod` VARCHAR(100) NULL,
  `amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `status` VARCHAR(30) NOT NULL DEFAULT 'posted',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_ledger_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_ledger_date` (`txnDate`),
  INDEX `idx_ledger_type` (`entryType`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `application_forms` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `slug` VARCHAR(100) NOT NULL UNIQUE,
  `title` VARCHAR(180) NOT NULL,
  `formType` VARCHAR(40) NOT NULL DEFAULT 'admission',
  `description` TEXT NULL,
  `fieldsJson` LONGTEXT NULL,
  `accessMode` VARCHAR(30) DEFAULT 'public',
  `accessToken` VARCHAR(100) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `maxSubmissions` INT DEFAULT 0,
  `submissionCount` INT DEFAULT 0,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_app_forms_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_applications` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `applicationId` VARCHAR(50) NOT NULL UNIQUE,
  `formId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `applicantName` VARCHAR(150) NOT NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `dataJson` LONGTEXT NULL,
  `status` VARCHAR(40) DEFAULT 'pending',
  `reviewedBy` VARCHAR(100) NULL,
  `reviewedAt` VARCHAR(100) NULL,
  `reviewNotes` TEXT NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_custom_app_form` (`formId`),
  INDEX `idx_custom_app_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pending_admissions` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `formId` VARCHAR(50) NULL,
  `applicationId` VARCHAR(50) NOT NULL UNIQUE,
  `name` VARCHAR(150) NOT NULL,
  `firstName` VARCHAR(100) NULL,
  `middleName` VARCHAR(100) NULL,
  `lastName` VARCHAR(100) NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `gender` VARCHAR(20) DEFAULT 'Male',
  `dob` VARCHAR(50) NULL,
  `bloodGroup` VARCHAR(20) NULL,
  `belt` VARCHAR(50) DEFAULT 'White Belt',
  `membershipPlan` VARCHAR(50) DEFAULT 'Monthly',
  `medicalNotes` TEXT NULL,
  `parentName` VARCHAR(150) NULL,
  `emergName` VARCHAR(150) NULL,
  `emergPhone` VARCHAR(50) NULL,
  `emergRelation` VARCHAR(100) DEFAULT 'Parent / Guardian',
  `address` TEXT NULL,
  `city` VARCHAR(100) DEFAULT 'Jaipur',
  `state` VARCHAR(100) DEFAULT 'Rajasthan',
  `pincode` VARCHAR(20) NULL,
  `govIdType` VARCHAR(50) DEFAULT 'Aadhaar Card',
  `govIdNumber` VARCHAR(100) NULL,
  `avatar` LONGTEXT NULL,
  `documentsJson` LONGTEXT NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `submittedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `approvedBy` VARCHAR(150) NULL,
  `assignedStudentId` VARCHAR(50) NULL,
  `rejectedAt` VARCHAR(100) NULL,
  `rejectedBy` VARCHAR(150) NULL,
  `rejectionReason` TEXT NULL,
  INDEX `idx_padm_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_padm_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `belt_exams` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `formId` VARCHAR(50) NULL,
  `examAppId` VARCHAR(50) NOT NULL UNIQUE,
  `studentId` VARCHAR(50) NOT NULL,
  `candidateName` VARCHAR(150) NULL,
  `dojoBranch` VARCHAR(50) DEFAULT 'HQ',
  `joinDate` VARCHAR(50) NULL,
  `matHours` INT DEFAULT 0,
  `currentBelt` VARCHAR(50) DEFAULT 'White Belt',
  `targetBelt` VARCHAR(50) DEFAULT 'Yellow Belt',
  `instructorRec` TEXT NULL,
  `notes` TEXT NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `approvedBy` VARCHAR(150) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `rejectedBy` VARCHAR(150) NULL,
  `rejectedAt` VARCHAR(100) NULL,
  `rejectionReason` TEXT NULL,
  `submittedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_exam_inst_branch` (`institutionId`, `dojoBranch`),
  INDEX `idx_exam_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `smtp_profiles` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `name` VARCHAR(120) NOT NULL,
  `host` VARCHAR(180) NOT NULL,
  `port` INT NOT NULL DEFAULT 587,
  `encryption` VARCHAR(20) NOT NULL DEFAULT 'tls',
  `username` VARCHAR(180) NULL,
  `passwordEnc` TEXT NULL,
  `fromName` VARCHAR(150) NULL,
  `fromEmail` VARCHAR(150) NULL,
  `isDefault` TINYINT(1) DEFAULT 0,
  `status` VARCHAR(30) DEFAULT 'active',
  `lastTestedAt` VARCHAR(100) NULL,
  `lastTestStatus` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_smtp_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_templates` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `code` VARCHAR(80) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `bodyHtml` LONGTEXT NOT NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_tmpl_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `profileId` VARCHAR(50) NULL,
  `category` VARCHAR(100) NULL,
  `targetEmail` VARCHAR(150) NULL,
  `targetName` VARCHAR(150) NULL,
  `subject` VARCHAR(255) NULL,
  `subtitle` VARCHAR(255) NULL,
  `contentHtml` LONGTEXT NULL,
  `triggeredBy` VARCHAR(150) NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `retryCount` INT DEFAULT 0,
  `nextRetryAt` VARCHAR(100) NULL,
  `error` TEXT NULL,
  `timestamp` VARCHAR(100) NULL,
  `metaJson` LONGTEXT NULL,
  INDEX `idx_elogs_inst_status` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `whatsapp_configs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `provider` VARCHAR(50) NOT NULL DEFAULT 'meta_cloud_api',
  `phoneNumberId` VARCHAR(100) NULL,
  `businessAccountId` VARCHAR(100) NULL,
  `apiToken` TEXT NULL,
  `webhookVerifyToken` VARCHAR(120) NULL,
  `apiBaseUrl` VARCHAR(255) NULL,
  `senderName` VARCHAR(150) NULL,
  `senderPhone` VARCHAR(50) NULL,
  `messageSignature` VARCHAR(180) NULL,
  `consentRequired` TINYINT(1) DEFAULT 1,
  `notificationPrefsJson` LONGTEXT NULL,
  `qrPairingData` TEXT NULL,
  `connectionStatus` VARCHAR(40) DEFAULT 'disconnected',
  `connectedDevice` VARCHAR(150) NULL,
  `connectedAccount` VARCHAR(150) NULL,
  `connectedPhone` VARCHAR(50) NULL,
  `lastCheckedAt` VARCHAR(100) NULL,
  `status` VARCHAR(30) DEFAULT 'inactive',
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_wa_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `whatsapp_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `recipientName` VARCHAR(150) NULL,
  `recipientPhone` VARCHAR(50) NOT NULL,
  `category` VARCHAR(80) NULL,
  `templateName` VARCHAR(120) NULL,
  `messageText` TEXT NULL,
  `providerMessageId` VARCHAR(120) NULL,
  `status` VARCHAR(40) DEFAULT 'pending',
  `error` TEXT NULL,
  `triggeredBy` VARCHAR(150) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_walogs_inst_status` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `job_queue` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `jobType` VARCHAR(80) NOT NULL,
  `payloadJson` LONGTEXT NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
  `attempts` INT NOT NULL DEFAULT 0,
  `maxAttempts` INT NOT NULL DEFAULT 3,
  `lastError` TEXT NULL,
  `runAt` VARCHAR(100) NULL,
  `completedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_jobs_status` (`status`, `runAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `userId` VARCHAR(50) NULL,
  `title` VARCHAR(255) NULL,
  `subtitle` TEXT NULL,
  `timestamp` VARCHAR(100) NULL,
  `type` VARCHAR(50) DEFAULT 'system',
  `user` VARCHAR(150) NULL,
  `action` TEXT NULL,
  `isRead` TINYINT(1) DEFAULT 0,
  `isPrivateRoot` TINYINT(1) DEFAULT 0,
  INDEX `idx_actlogs_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `actorUserId` VARCHAR(50) NULL,
  `actorUsername` VARCHAR(100) NULL,
  `actorName` VARCHAR(150) NULL,
  `actorRole` VARCHAR(50) NULL,
  `module` VARCHAR(80) NOT NULL,
  `action` VARCHAR(80) NOT NULL,
  `entityType` VARCHAR(80) NULL,
  `entityId` VARCHAR(80) NULL,
  `summary` TEXT NOT NULL,
  `detailsJson` LONGTEXT NULL,
  `status` VARCHAR(20) DEFAULT 'success',
  `timezone` VARCHAR(64) NULL,
  `ipAddress` VARCHAR(60) NULL,
  `userAgent` VARCHAR(255) NULL,
  `isPrivateRoot` TINYINT(1) DEFAULT 0,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_audit_inst_mod` (`institutionId`, `module`),
  INDEX `idx_audit_created` (`createdAt`),
  INDEX `idx_audit_actor` (`actorUsername`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sessions` (
  `token` VARCHAR(100) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `activeBranchId` VARCHAR(50) NULL,
  `userJson` LONGTEXT NOT NULL,
  `ipAddress` VARCHAR(60) NULL,
  `userAgent` VARCHAR(255) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `rateKey` VARCHAR(150) NOT NULL PRIMARY KEY,
  `hits` INT NOT NULL DEFAULT 0,
  `windowStart` INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(80) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `tokenHash` VARCHAR(128) NOT NULL,
  `expiresAt` VARCHAR(100) NOT NULL,
  `usedAt` VARCHAR(100) NULL,
  `requestedBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  UNIQUE KEY `uniq_pwd_reset_token` (`tokenHash`),
  KEY `idx_pwd_reset_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `password_history` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(80) NOT NULL,
  `passwordHash` VARCHAR(255) NOT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  KEY `idx_password_history_user` (`userId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `mfa_challenges` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(80) NOT NULL,
  `payloadJson` LONGTEXT NOT NULL,
  `expiresAt` VARCHAR(100) NOT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  KEY `idx_mfa_challenges_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_policies` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'global',
  `role` VARCHAR(50) NOT NULL,
  `permissionsJson` LONGTEXT NOT NULL,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_rbac_inst_role` (`institutionId`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `message_templates` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `code` VARCHAR(80) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `whatsappTemplateName` VARCHAR(120) NULL,
  `subject` VARCHAR(255) NOT NULL,
  `emailBodyHtml` LONGTEXT NOT NULL,
  `whatsappBodyText` TEXT NOT NULL,
  `variablesJson` TEXT NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_msg_tmpl_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `eventCode` VARCHAR(80) NOT NULL,
  `recipientType` VARCHAR(40) DEFAULT 'student',
  `recipientName` VARCHAR(150) NULL,
  `recipientPhone` VARCHAR(50) NULL,
  `recipientEmail` VARCHAR(150) NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `templateCode` VARCHAR(80) NULL,
  `subject` VARCHAR(255) NULL,
  `messageText` TEXT NULL,
  `emailHtml` TEXT NULL,
  `whatsappStatus` VARCHAR(30) DEFAULT 'pending',
  `emailStatus` VARCHAR(30) DEFAULT 'pending',
  `providerMessageId` VARCHAR(120) NULL,
  `attempts` INT NOT NULL DEFAULT 0,
  `maxAttempts` INT NOT NULL DEFAULT 3,
  `lastError` TEXT NULL,
  `consentObtained` TINYINT(1) DEFAULT 1,
  `isRead` TINYINT(1) DEFAULT 0,
  `readAt` VARCHAR(100) NULL,
  `scheduledAt` VARCHAR(100) NULL,
  `sentAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_notif_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_notif_status` (`whatsappStatus`, `emailStatus`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `automation_workflows` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'all',
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(50) NOT NULL DEFAULT 'custom',
  `triggerEvent` VARCHAR(80) NOT NULL,
  `scheduleCron` VARCHAR(80) NULL,
  `delayMinutes` INT DEFAULT 0,
  `offsetDays` INT DEFAULT 0,
  `templateCode` VARCHAR(80) NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `targetAudience` VARCHAR(40) DEFAULT 'student',
  `isActive` TINYINT(1) DEFAULT 1,
  `maxRetries` INT DEFAULT 3,
  `lastRunAt` VARCHAR(100) NULL,
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_wf_inst_trigger` (`institutionId`, `triggerEvent`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `workflow_execution_logs` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `workflowId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `targetKey` VARCHAR(180) NOT NULL UNIQUE,
  `triggerEvent` VARCHAR(80) NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'executed',
  `notificationId` VARCHAR(60) NULL,
  `details` TEXT NULL,
  `executedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_wfel_wf` (`workflowId`, `executedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `support_tickets` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `ticketId` VARCHAR(50) NOT NULL UNIQUE,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `userId` VARCHAR(50) NULL,
  `studentId` VARCHAR(50) NULL,
  `requesterName` VARCHAR(150) NOT NULL,
  `requesterRole` VARCHAR(50) DEFAULT 'member',
  `category` VARCHAR(80) DEFAULT 'General Query',
  `subject` VARCHAR(200) NOT NULL,
  `description` TEXT NOT NULL,
  `priority` VARCHAR(30) DEFAULT 'normal',
  `status` VARCHAR(30) DEFAULT 'open',
  `adminReply` TEXT NULL,
  `assignedTo` VARCHAR(100) NULL,
  `assignedRole` VARCHAR(50) NULL,
  `escalationLevel` INT DEFAULT 0,
  `escalatedBy` VARCHAR(100) NULL,
  `escalatedAt` VARCHAR(100) NULL,
  `resolvedBy` VARCHAR(100) NULL,
  `resolvedAt` VARCHAR(100) NULL,
  `screenshot` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_tkt_inst_status` (`institutionId`, `status`),
  INDEX `idx_tkt_user` (`userId`),
  INDEX `idx_tkt_inst_level` (`institutionId`, `escalationLevel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `support_ticket_events` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `ticketId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `action` VARCHAR(40) NOT NULL,
  `fromLevel` INT DEFAULT 0,
  `toLevel` INT DEFAULT 0,
  `actorId` VARCHAR(50) NULL,
  `actorName` VARCHAR(150) NULL,
  `actorRole` VARCHAR(50) NULL,
  `note` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_tktev_ticket` (`ticketId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `version_history` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `version` VARCHAR(30) NOT NULL UNIQUE,
  `title` VARCHAR(180) NOT NULL,
  `notes` TEXT NULL,
  `releasedBy` VARCHAR(100) NULL,
  `releasedAt` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `training_schedules` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'all',
  `dayOfWeek` VARCHAR(30) NOT NULL,
  `startTime` VARCHAR(20) NOT NULL DEFAULT '17:30',
  `endTime` VARCHAR(20) NOT NULL DEFAULT '19:00',
  `sessionTitle` VARCHAR(150) NOT NULL,
  `programFocus` VARCHAR(150) NULL,
  `instructorName` VARCHAR(120) NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `sortOrder` INT DEFAULT 1,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_sched_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `payment_orders` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `userId` VARCHAR(100) NULL,
  `studentId` VARCHAR(100) NULL,
  `studentName` VARCHAR(150) NULL,
  `invoiceId` VARCHAR(100) NULL,
  `provider` VARCHAR(30) NOT NULL,
  `providerMode` VARCHAR(30) NULL,
  `orderMode` VARCHAR(30) NOT NULL DEFAULT 'upi',
  `orderAmount` DECIMAL(10,2) NOT NULL,
  `discount` DECIMAL(10,2) NOT NULL DEFAULT 0,
  `finalPaid` DECIMAL(10,2) NOT NULL,
  `paymentMethod` VARCHAR(50) NULL,
  `paymentInstructions` TEXT NULL,
  `upiId` VARCHAR(150) NULL,
  `upiPayloadUrl` TEXT NULL,
  `referenceKey` VARCHAR(200) NULL,
  `providerOrderId` VARCHAR(200) NULL,
  `providerTransactionId` VARCHAR(200) NULL,
  `providerAuthToken` TEXT NULL,
  `providerRedirectUrl` TEXT NULL,
  `providerPayload` TEXT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
  `currency` VARCHAR(3) NULL DEFAULT 'INR',
  `transactionRef` VARCHAR(200) NULL,
  `customerUpi` VARCHAR(150) NULL,
  `failureReason` VARCHAR(500) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `verifiedAt` VARCHAR(100) NULL,
  `recordedInvoiceId` VARCHAR(100) NULL,
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pay_orders_inst_status` (`institutionId`, `status`),
  UNIQUE KEY `uniq_pay_orders_reference` (`referenceKey`),
  UNIQUE KEY `uniq_pay_orders_provider_order` (`provider`, `providerOrderId`),
  UNIQUE KEY `uniq_pay_orders_provider_txn` (`provider`, `providerTransactionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_approval_events` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `userId` VARCHAR(50) NOT NULL,
  `action` VARCHAR(40) NOT NULL,
  `fromStatus` VARCHAR(30) NULL,
  `toStatus` VARCHAR(30) NULL,
  `actorId` VARCHAR(50) NULL,
  `actorName` VARCHAR(150) NULL,
  `actorRole` VARCHAR(50) NULL,
  `note` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_user_approval_events_user` (`userId`),
  INDEX `idx_user_approval_events_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `bug_reports` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `userId` VARCHAR(50) NULL,
  `reporterName` VARCHAR(150) NULL,
  `reporterEmail` VARCHAR(150) NULL,
  `reporterRole` VARCHAR(50) NULL,
  `reporterPhone` VARCHAR(50) NULL,
  `subject` VARCHAR(255) NOT NULL,
  `description` TEXT NOT NULL,
  `bugType` VARCHAR(60) DEFAULT 'Other',
  `priority` VARCHAR(30) DEFAULT 'normal',
  `errorInfo` TEXT NULL,
  `pageUrl` TEXT NULL,
  `userAgent` TEXT NULL,
  `screenshot` LONGTEXT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'open',
  `adminNotes` TEXT NULL,
  `reviewedBy` VARCHAR(150) NULL,
  `reviewedAt` VARCHAR(100) NULL,
  `resolvedBy` VARCHAR(150) NULL,
  `resolvedAt` VARCHAR(100) NULL,
  `closedBy` VARCHAR(150) NULL,
  `closedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_bug_reports_status` (`status`),
  INDEX `idx_bug_reports_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `public_bug_reports` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `referenceId` VARCHAR(60) NOT NULL,
  `reporterName` VARCHAR(150) NULL,
  `reporterEmail` VARCHAR(150) NULL,
  `subject` VARCHAR(255) NOT NULL,
  `description` TEXT NOT NULL,
  `bugType` VARCHAR(60) DEFAULT 'Other',
  `pageUrl` TEXT NULL,
  `environment` VARCHAR(255) NULL,
  `userAgent` TEXT NULL,
  `ipAddress` VARCHAR(60) NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'open',
  `adminNotes` TEXT NULL,
  `reviewedBy` VARCHAR(150) NULL,
  `reviewedAt` VARCHAR(100) NULL,
  `resolvedBy` VARCHAR(150) NULL,
  `resolvedAt` VARCHAR(100) NULL,
  `closedBy` VARCHAR(150) NULL,
  `closedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  UNIQUE KEY `uniq_public_bug_reports_reference` (`referenceId`),
  INDEX `idx_public_bug_reports_status` (`status`),
  INDEX `idx_public_bug_reports_created` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `enquiries` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `enquiryId` VARCHAR(50) NOT NULL UNIQUE,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `name` VARCHAR(180) NOT NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `source` VARCHAR(50) DEFAULT 'walk_in',
  `interest` VARCHAR(150) NULL,
  `status` VARCHAR(30) DEFAULT 'new',
  `priority` VARCHAR(30) DEFAULT 'normal',
  `assignedTo` VARCHAR(50) NULL,
  `assignedName` VARCHAR(150) NULL,
  `ownerUserId` VARCHAR(50) NULL,
  `nextFollowUpAt` VARCHAR(100) NULL,
  `lastContactedAt` VARCHAR(100) NULL,
  `convertedAt` VARCHAR(100) NULL,
  `convertedStudentId` VARCHAR(50) NULL,
  `convertedAdmissionId` VARCHAR(50) NULL,
  `lostReason` TEXT NULL,
  `notes` TEXT NULL,
  `tagsJson` LONGTEXT NULL,
  `customJson` LONGTEXT NULL,
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_enquiries_inst_status` (`institutionId`, `status`),
  INDEX `idx_enquiries_followup` (`institutionId`, `nextFollowUpAt`),
  INDEX `idx_enquiries_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `enquiry_activities` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `enquiryId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `activityType` VARCHAR(50) NOT NULL DEFAULT 'note',
  `statusFrom` VARCHAR(30) NULL,
  `statusTo` VARCHAR(30) NULL,
  `subject` VARCHAR(200) NULL,
  `note` TEXT NULL,
  `nextFollowUpAt` VARCHAR(100) NULL,
  `channel` VARCHAR(40) NULL,
  `actorId` VARCHAR(50) NULL,
  `actorName` VARCHAR(150) NULL,
  `actorRole` VARCHAR(50) NULL,
  `metaJson` LONGTEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_enquiry_activities_enquiry` (`enquiryId`),
  INDEX `idx_enquiry_activities_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `training_batches` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `name` VARCHAR(150) NOT NULL,
  `code` VARCHAR(50) NULL,
  `program` VARCHAR(150) NULL,
  `levelLabel` VARCHAR(100) NULL,
  `coachUserId` VARCHAR(50) NULL,
  `coachName` VARCHAR(150) NULL,
  `capacity` INT DEFAULT 30,
  `scheduleJson` LONGTEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_batches_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `batch_members` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `batchId` VARCHAR(50) NOT NULL,
  `studentId` VARCHAR(50) NOT NULL,
  `assignedAt` VARCHAR(100) NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  UNIQUE KEY `uniq_batch_member` (`batchId`, `studentId`),
  INDEX `idx_batch_members_student` (`studentId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `equipment_assets` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(80) DEFAULT 'General',
  `assetCode` VARCHAR(50) NULL,
  `quantity` INT DEFAULT 1,
  `conditionStatus` VARCHAR(40) DEFAULT 'good',
  `notes` TEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_equipment_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `facilities` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `name` VARCHAR(150) NOT NULL,
  `facilityType` VARCHAR(80) DEFAULT 'General',
  `capacity` INT DEFAULT 0,
  `notes` TEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_facilities_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_policy_history` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'global',
  `role` VARCHAR(50) NOT NULL,
  `permissionsJson` LONGTEXT NOT NULL,
  `changedBy` VARCHAR(100) NULL,
  `changeSummary` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_rbac_hist_inst_role` (`institutionId`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `partial_payment_requests` (
  `id` VARCHAR(50) PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `studentId` VARCHAR(50) NOT NULL,
  `studentName` VARCHAR(150) NULL,
  `userId` VARCHAR(50) NULL,
  `requestedAmount` DECIMAL(12,2) DEFAULT 0,
  `approvedAmount` DECIMAL(12,2) DEFAULT 0,
  `reason` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'requested',
  `decidedBy` VARCHAR(50) NULL,
  `decidedByName` VARCHAR(150) NULL,
  `decidedRole` VARCHAR(50) NULL,
  `decisionNote` TEXT NULL,
  `decidedAt` VARCHAR(100) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_partial_pay_student` (`institutionId`, `studentId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_identities` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `address` VARCHAR(160) NOT NULL,
  `purpose` VARCHAR(120) NOT NULL,
  `description` TEXT NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_email_identity_address` (`address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `dynamic_forms` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'draft',
  `version` INT NOT NULL DEFAULT 1,
  `accessMode` VARCHAR(30) NOT NULL DEFAULT 'internal',
  `allowedRolesJson` LONGTEXT NULL,
  `requireAuth` TINYINT(1) DEFAULT 1,
  `allowPublic` TINYINT(1) DEFAULT 0,
  `submitMessage` TEXT NULL,
  `notifyEmail` VARCHAR(160) NULL,
  `settingsJson` LONGTEXT NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  `publishedAt` VARCHAR(100) NULL,
  `startsAt` VARCHAR(100) NULL,
  `endsAt` VARCHAR(100) NULL,
  `timezone` VARCHAR(64) NULL,
  `maxSubmissions` INT DEFAULT 0,
  `onePerMember` TINYINT(1) DEFAULT 0,
  `closedAt` VARCHAR(100) NULL,
  `closedReason` VARCHAR(60) NULL,
  `themeJson` LONGTEXT NULL,
  UNIQUE KEY `uniq_dynamic_forms_slug` (`slug`), INDEX `idx_dynamic_forms_inst` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `dynamic_form_versions` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `formId` VARCHAR(60) NOT NULL,
  `version` INT NOT NULL,
  `schemaJson` LONGTEXT NOT NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_dfv_form` (`formId`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `dynamic_form_submissions` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `formId` VARCHAR(60) NOT NULL,
  `formVersion` INT DEFAULT 1,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `userId` VARCHAR(60) NULL,
  `responderName` VARCHAR(160) NULL,
  `responderEmail` VARCHAR(160) NULL,
  `dataJson` LONGTEXT NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'submitted',
  `ipAddress` VARCHAR(60) NULL,
  `userAgent` VARCHAR(255) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_dfs_form` (`formId`, `createdAt`), INDEX `idx_dfs_inst` (`institutionId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `dynamic_form_submission_events` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `submissionId` VARCHAR(60) NOT NULL,
  `formId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `action` VARCHAR(40) NOT NULL,
  `actorId` VARCHAR(60) NULL,
  `actorName` VARCHAR(160) NULL,
  `note` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_dfse_submission` (`submissionId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tenant_subscriptions` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `planId` VARCHAR(80) NOT NULL DEFAULT 'default',
  `planName` VARCHAR(160) NULL,
  `billingCycle` VARCHAR(30) NOT NULL DEFAULT 'monthly',
  `billingMonths` INT DEFAULT 1,
  `branches` INT DEFAULT 1,
  `includedBranches` INT DEFAULT 1,
  `basePrice` DECIMAL(12,2) DEFAULT 0,
  `branchAddOnRate` DECIMAL(12,2) DEFAULT 0,
  `branchAddOns` DECIMAL(12,2) DEFAULT 0,
  `addonTotal` DECIMAL(12,2) DEFAULT 0,
  `addonLinesJson` LONGTEXT NULL,
  `discountPct` DECIMAL(8,2) DEFAULT 0,
  `discountCode` VARCHAR(60) NULL,
  `discountAmount` DECIMAL(12,2) DEFAULT 0,
  `subtotal` DECIMAL(12,2) DEFAULT 0,
  `taxRate` DECIMAL(8,4) DEFAULT 0,
  `taxAmount` DECIMAL(12,2) DEFAULT 0,
  `total` DECIMAL(12,2) DEFAULT 0,
  `adjustmentTotal` DECIMAL(12,2) DEFAULT 0,
  `adjustmentReason` TEXT NULL,
  `currency` VARCHAR(10) DEFAULT 'INR',
  `trialDays` INT DEFAULT 0,
  `pricingVersion` INT DEFAULT 1,
  `status` VARCHAR(30) NOT NULL DEFAULT 'active',
  `startsAt` VARCHAR(40) NULL,
  `currentPeriodEnd` VARCHAR(40) NULL,
  `notes` TEXT NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_tenant_subscriptions_inst` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tenant_subscription_history` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `subscriptionId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `action` VARCHAR(60) NOT NULL,
  `summary` TEXT NULL,
  `snapshotJson` LONGTEXT NULL,
  `actorId` VARCHAR(80) NULL,
  `actorName` VARCHAR(160) NULL,
  `actorRole` VARCHAR(60) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_tenant_subscription_history_sub` (`subscriptionId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `api_refresh_tokens` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `tokenHash` VARCHAR(128) NOT NULL,
  `userId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `deviceId` VARCHAR(160) NULL,
  `expiresAt` VARCHAR(100) NOT NULL,
  `revokedAt` VARCHAR(100) NULL,
  `revokedReason` VARCHAR(80) NULL,
  `replacedBy` VARCHAR(128) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  UNIQUE KEY `uniq_api_refresh_hash` (`tokenHash`),
  INDEX `idx_api_refresh_user` (`userId`, `expiresAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `api_devices` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `deviceId` VARCHAR(160) NOT NULL,
  `platform` VARCHAR(30) NOT NULL DEFAULT 'web',
  `appVersion` VARCHAR(40) NULL,
  `osVersion` VARCHAR(80) NULL,
  `deviceName` VARCHAR(160) NULL,
  `pushToken` TEXT NULL,
  `pushProvider` VARCHAR(40) NULL,
  `pushEnabled` TINYINT(1) DEFAULT 0,
  `isActive` TINYINT(1) DEFAULT 1,
  `lastSeenAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  UNIQUE KEY `uniq_api_device_user` (`userId`, `deviceId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `support_ticket_comments` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `ticketId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `authorId` VARCHAR(60) NULL,
  `authorName` VARCHAR(160) NULL,
  `authorRole` VARCHAR(50) NULL,
  `body` TEXT NOT NULL,
  `isInternal` TINYINT(1) DEFAULT 0,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_stc_ticket` (`ticketId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `support_ticket_attachments` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `ticketId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `uploaderId` VARCHAR(60) NULL,
  `uploaderName` VARCHAR(160) NULL,
  `fileName` VARCHAR(200) NOT NULL,
  `mimeType` VARCHAR(100) NOT NULL,
  `sizeBytes` INT DEFAULT 0,
  `contentData` LONGTEXT NOT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_sta_ticket` (`ticketId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_trainer_availability` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `dayOfWeek` VARCHAR(20) NOT NULL,
  `startTime` VARCHAR(10) NOT NULL,
  `endTime` VARCHAR(10) NOT NULL,
  `maxClients` INT DEFAULT 1,
  `isActive` TINYINT(1) DEFAULT 1,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pt_avail_trainer` (`institutionId`, `trainerId`, `dayOfWeek`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_assignments` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `memberId` VARCHAR(80) NOT NULL,
  `memberName` VARCHAR(160) NULL,
  `memberUserId` VARCHAR(60) NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `trainerName` VARCHAR(160) NULL,
  `assignmentType` VARCHAR(20) NOT NULL DEFAULT 'individual',
  `groupName` VARCHAR(120) NULL,
  `startDate` VARCHAR(20) NOT NULL,
  `endDate` VARCHAR(20) NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `notes` TEXT NULL,
  `assignedBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pt_assign_trainer` (`institutionId`, `trainerId`, `status`), INDEX `idx_pt_assign_member` (`institutionId`, `memberId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_assignment_history` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `assignmentId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `action` VARCHAR(60) NOT NULL,
  `note` TEXT NULL,
  `actorId` VARCHAR(60) NULL,
  `actorName` VARCHAR(160) NULL,
  `actorRole` VARCHAR(50) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_pt_hist_assignment` (`assignmentId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_member_profiles` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `assignmentId` VARCHAR(60) NOT NULL,
  `memberId` VARCHAR(80) NOT NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `goalsJson` LONGTEXT NULL,
  `assessmentsJson` LONGTEXT NULL,
  `medicalNotes` TEXT NULL,
  `trainerNotes` TEXT NULL,
  `updatedBy` VARCHAR(80) NULL,
  `updatedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_pt_profile_assignment` (`assignmentId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_workout_plans` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `assignmentId` VARCHAR(60) NULL,
  `memberId` VARCHAR(80) NOT NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `goal` VARCHAR(180) NULL,
  `startDate` VARCHAR(20) NULL,
  `endDate` VARCHAR(20) NULL,
  `daysJson` LONGTEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `notes` TEXT NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pt_workout_member` (`institutionId`, `memberId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_diet_plans` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `assignmentId` VARCHAR(60) NULL,
  `memberId` VARCHAR(80) NOT NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `goal` VARCHAR(180) NULL,
  `mealsJson` LONGTEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `notes` TEXT NULL,
  `startDate` VARCHAR(20) NULL,
  `endDate` VARCHAR(20) NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pt_diet_member` (`institutionId`, `memberId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_sessions` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `assignmentId` VARCHAR(60) NULL,
  `memberId` VARCHAR(80) NOT NULL,
  `trainerId` VARCHAR(60) NOT NULL,
  `sessionDate` VARCHAR(20) NOT NULL,
  `startTime` VARCHAR(10) NULL,
  `endTime` VARCHAR(10) NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'scheduled',
  `attendanceStatus` VARCHAR(20) NULL,
  `notes` TEXT NULL,
  `memberFeedback` TEXT NULL,
  `trainerFeedback` TEXT NULL,
  `createdBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_pt_sessions_trainer` (`institutionId`, `trainerId`, `sessionDate`), INDEX `idx_pt_sessions_member` (`institutionId`, `memberId`, `sessionDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_audit_log` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `entityType` VARCHAR(40) NOT NULL,
  `entityId` VARCHAR(60) NOT NULL,
  `action` VARCHAR(60) NOT NULL,
  `actorId` VARCHAR(60) NULL,
  `actorName` VARCHAR(160) NULL,
  `actorRole` VARCHAR(50) NULL,
  `detailsJson` LONGTEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_pt_audit_entity` (`institutionId`, `entityType`, `entityId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `member_bmi_records` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `studentId` VARCHAR(80) NOT NULL,
  `memberName` VARCHAR(160) NULL,
  `memberUserId` VARCHAR(60) NULL,
  `measuredDate` VARCHAR(20) NOT NULL,
  `heightCm` REAL NULL,
  `weightKg` REAL NULL,
  `bmi` REAL NULL,
  `measuredTime` VARCHAR(10) NULL,
  `measuredAt` VARCHAR(40) NULL,
  `heightUnit` VARCHAR(10) DEFAULT 'cm',
  `weightUnit` VARCHAR(10) DEFAULT 'kg',
  `rawHeight` REAL NULL,
  `rawWeight` REAL NULL,
  `waistCm` REAL NULL,
  `hipCm` REAL NULL,
  `waistHipRatio` REAL NULL,
  `bodyFatPct` REAL NULL,
  `leanMassKg` REAL NULL,
  `muscleMassKg` REAL NULL,
  `bodyWaterPct` REAL NULL,
  `boneMassKg` REAL NULL,
  `restingHeartRate` INT NULL,
  `bpSystolic` INT NULL,
  `bpDiastolic` INT NULL,
  `source` VARCHAR(40) DEFAULT 'manual',
  `deviceMethod` VARCHAR(160) NULL,
  `customMeasurementsJson` LONGTEXT NULL,
  `notes` TEXT NULL,
  `trainerComment` TEXT NULL,
  `trainerId` VARCHAR(60) NULL,
  `trainerName` VARCHAR(160) NULL,
  `recordedBy` VARCHAR(80) NULL,
  `updatedBy` VARCHAR(80) NULL,
  `isDeleted` TINYINT(1) DEFAULT 0,
  `deletedAt` VARCHAR(100) NULL,
  `deletedBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_bmi_member` (`institutionId`, `studentId`, `measuredDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `member_bmi_preferences` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `userId` VARCHAR(60) NOT NULL,
  `unitSystem` VARCHAR(10) NOT NULL DEFAULT 'metric',
  `locale` VARCHAR(20) NULL,
  `dateFormat` VARCHAR(20) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_bmi_pref_user` (`institutionId`, `userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `member_bmi_record_audit` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `recordId` VARCHAR(80) NOT NULL,
  `studentId` VARCHAR(80) NOT NULL,
  `action` VARCHAR(40) NOT NULL,
  `actorId` VARCHAR(80) NULL,
  `actorName` VARCHAR(160) NULL,
  `actorRole` VARCHAR(60) NULL,
  `reason` TEXT NULL,
  `beforeJson` LONGTEXT NULL,
  `afterJson` LONGTEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_bmi_audit_record` (`institutionId`, `recordId`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `member_bmi_goals` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `studentId` VARCHAR(80) NOT NULL,
  `memberName` VARCHAR(160) NULL,
  `goalType` VARCHAR(30) NOT NULL DEFAULT 'weight',
  `targetValue` DECIMAL(10,2) NULL,
  `targetDate` VARCHAR(20) NULL,
  `startValue` DECIMAL(10,2) NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'active',
  `notes` TEXT NULL,
  `createdBy` VARCHAR(80) NULL,
  `updatedBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_bmi_goals_member` (`institutionId`, `studentId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pt_trainer_profiles` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `trainerId` VARCHAR(80) NOT NULL,
  `designation` VARCHAR(120) NULL,
  `qualifications` TEXT NULL,
  `specialties` VARCHAR(500) NULL,
  `bio` TEXT NULL,
  `experienceYears` DECIMAL(5,1) NULL,
  `updatedBy` VARCHAR(80) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_pt_trainer_profile` (`institutionId`, `trainerId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


<?php
/**
 * Category feature catalogue: what each business category is meant to offer, with honest status.
 *
 * Live entries are the runtime feature registry (feature_registry.php); their status comes from there and
 * they are enforced by oxyfitRequireFeature. Category-specific items below are roadmap entries: an item may
 * only carry a live status by naming a registry feature in 'feature'. 'foundation' notes existing code an
 * item would build on, and never implies the item itself works.
 */

require_once __DIR__ . '/feature_registry.php';

function oxyfitCatalogueItem(string $id, string $name, string $description, array $opts = []): array {
    return [
        'id' => $id,
        'name' => $name,
        'description' => $description,
        'feature' => $opts['feature'] ?? null,
        'status' => $opts['status'] ?? 'planned',
        'foundation' => $opts['foundation'] ?? '',
        'dependsOn' => $opts['dependsOn'] ?? [],
        'external' => $opts['external'] ?? '',
    ];
}

/** Category-specific roadmap items keyed by category ID. Shared features are not repeated here. */
function oxyfitCategorySpecificCatalogue(): array {
    $i = 'oxyfitCatalogueItem';
    $booking = fn(string $p, string $what) => [
        $i("$p.class_booking", 'Class booking with capacity', "Members book $what against a published capacity; the server refuses bookings over capacity.", ['feature' => 'booking.sessions', 'foundation' => 'Shared booking foundation (/booking/sessions) enforces capacity on published sessions', 'dependsOn' => ['schedules.timetable']]),
        $i("$p.waitlist", 'Waitlist and automatic promotion', 'A full class keeps an ordered waitlist; a cancellation promotes the next member and notifies them.', ['feature' => 'booking.waitlist', 'foundation' => 'Ordered waitlist with automatic promotion on cancellation', 'dependsOn' => ['booking.sessions']]),
    ];
    $guardian = fn(string $p) => $i("$p.guardian_portal", 'Guardian access for minors', 'A parent or guardian signs in to see attendance, fees and progress for their linked children only.', ['foundation' => 'member portal and member role', 'dependsOn' => ['members.directory']]);

    return [
        'gym_fitness' => array_merge($booking('gym', 'group classes'), [
            $i('gym.exercise_library', 'Exercise library', 'Tenant-managed exercises with muscle group, equipment and instructions, reused by workout plans.', ['foundation' => 'PT workout plans store free-text exercises (pt.programmes)']),
            $i('gym.workout_logging', 'Workout logging', 'Members and trainers record sets, reps and loads against an assigned plan.', ['dependsOn' => ['gym.exercise_library', 'pt.programmes']]),
            $i('gym.body_measurements', 'Body measurements history', 'Girth and weight measurements over time alongside BMI; presented as fitness tracking, not medical assessment.', ['foundation' => 'BMI records (fitness.bmi)', 'dependsOn' => ['fitness.bmi']]),
            $i('gym.progress_photos', 'Progress photos', 'Private member progress photos with consent, visible only to the member and assigned trainer.', ['dependsOn' => ['members.directory']]),
            $i('gym.fitness_assessments', 'Fitness assessments', 'Structured fitness tests (strength, endurance, flexibility) with scheduled re-tests.', ['foundation' => 'BMI records and PT member profiles']),
            $i('gym.family_memberships', 'Family memberships', 'One paying account covers several members with shared validity and per-member attendance.', ['foundation' => 'membership lifecycle (members.memberships)', 'dependsOn' => ['members.memberships', 'finance.fees']]),
            $i('gym.corporate_memberships', 'Corporate memberships', 'Employer-sponsored memberships with a billing contact, seat limit and consolidated invoice.', ['dependsOn' => ['members.memberships', 'finance.invoices_gst']]),
            $i('gym.guest_passes', 'Guest and day passes', 'Time-limited passes for non-members with check-in and payment.', ['dependsOn' => ['attendance.checkin', 'finance.fees']]),
            $i('gym.lockers', 'Locker management', 'Locker allocation, rental period, deposits and release.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('gym.equipment_maintenance', 'Equipment maintenance schedule', 'Preventive maintenance plans with due dates, service records and out-of-service status.', ['foundation' => 'equipment register (inventory.equipment)', 'dependsOn' => ['inventory.equipment']]),
            $i('gym.access_control', 'Turnstile and access-control integration', 'Check-in through a door controller, refusing expired memberships.', ['external' => 'Requires a supported access-control provider and device credentials', 'dependsOn' => ['attendance.checkin']]),
            $i('gym.challenges', 'Challenges and leaderboards', 'Time-boxed attendance or workout challenges with opt-in leaderboards.', ['dependsOn' => ['attendance.checkin']]),
            $i('gym.goal_tracking', 'Goal tracking', 'Member goals (weight, attendance, strength) with progress against target dates.', ['dependsOn' => ['gym.body_measurements']]),
        ]),
        'yoga_meditation' => array_merge($booking('yoga', 'sessions'), [
            $i('yoga.class_packs', 'Class packs and drop-in credits', 'Prepaid class credits consumed per attended session, with expiry.', ['feature' => 'booking.packs', 'foundation' => 'Shared class packs with credit ledger and expiry (/booking/packs)', 'dependsOn' => ['booking.sessions']]),
            $i('yoga.styles_levels', 'Styles and levels', 'Tenant-defined styles (for example Hatha, Vinyasa) and levels used to classify sessions.', ['foundation' => 'category level options in business_categories.php']),
            $i('yoga.instructor_certifications', 'Instructor certifications', 'Certification records with expiry reminders; lapsed instructors are flagged on the timetable.', ['dependsOn' => ['staff.directory']]),
            $i('yoga.workshops', 'Workshops and retreats', 'One-off paid events with separate capacity, pricing and attendee lists.', ['dependsOn' => ['finance.fees']]),
            $i('yoga.live_online', 'Live online sessions', 'Online session links issued only to booked members.', ['external' => 'Requires a configured video-meeting provider', 'dependsOn' => ['yoga.class_booking']]),
            $i('yoga.practice_log', 'Practice and meditation log', 'Members record practice minutes; streaks are motivational only.', ['dependsOn' => ['members.directory']]),
            $i('yoga.practice_streaks', 'Practice streaks', 'Attendance and practice streaks shown on the member portal.', ['dependsOn' => ['yoga.practice_log', 'attendance.checkin']]),
            $i('yoga.mat_rentals', 'Mat and prop rentals', 'Rental of mats and props per session with stock tracking.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('yoga.teacher_training', 'Teacher training programmes', 'Multi-week programmes with modules, attendance requirements and completion records.', ['dependsOn' => ['attendance.checkin']]),
            $i('yoga.wellbeing_declaration', 'Pre-participation declaration', 'A self-declaration form before first class; stored as a declaration, not a medical assessment.', ['foundation' => 'dynamic forms (forms.builder)', 'dependsOn' => ['forms.builder']]),
            $i('yoga.private_sessions', 'Private sessions', 'One-to-one sessions booked against instructor availability.', ['foundation' => 'PT availability and sessions (pt.sessions)']),
            $i('yoga.session_themes', 'Session themes and sequences', 'Instructors plan sequences per session and reuse them.', ['dependsOn' => ['schedules.timetable']]),
        ]),
        'zumba_dance' => array_merge($booking('dance', 'classes'), [
            $i('dance.class_packs', 'Class packs', 'Prepaid class credits consumed on attendance.', ['feature' => 'booking.packs', 'foundation' => 'Shared class packs with credit ledger and expiry (/booking/packs)', 'dependsOn' => ['booking.sessions']]),
            $i('dance.trial_classes', 'Trial classes', 'Free or discounted first class linked to the CRM lead.', ['foundation' => 'CRM leads (crm.leads)', 'dependsOn' => ['crm.leads']]),
            $i('dance.styles', 'Dance style catalogue', 'Tenant-defined styles used to classify classes and instructors.', []),
            $i('dance.levels', 'Level progression', 'Beginner to advanced levels with instructor-approved promotion.', ['foundation' => 'category level options in business_categories.php']),
            $i('dance.choreography_library', 'Choreography library', 'Routines with music reference and video notes for instructors.', []),
            $i('dance.performance_groups', 'Performance groups', 'Selected members grouped for shows with separate rehearsal schedules.', ['dependsOn' => ['schedules.timetable']]),
            $i('dance.recitals', 'Recitals and events', 'Event planning with participant lists, fees and ticketing.', ['dependsOn' => ['finance.fees']]),
            $i('dance.costumes', 'Costume management', 'Costume stock, sizing, issue and return per performer.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('dance.music_licences', 'Music licence register', 'Record of music licences and expiry dates; OxyFit does not verify licensing compliance.', []),
            $i('dance.instructor_rotation', 'Instructor rotation', 'Rotating instructors across classes with substitution tracking.', ['dependsOn' => ['staff.directory', 'schedules.timetable']]),
            $i('dance.guest_instructors', 'Guest instructor workshops', 'Paid workshops with external instructors and revenue split.', ['dependsOn' => ['finance.fees']]),
        ]),
        'martial_arts' => [
            $i('martial.belt_ranks_live', 'Belt, kyu and dan ranks', 'Rank progression for each student.', ['feature' => 'martial.belt_ranks']),
            $i('martial.belt_exams_live', 'Belt grading examinations', 'Exam applications, fees and results.', ['feature' => 'martial.belt_exams']),
            $i('martial.admissions_live', 'Admission intake', 'Public admission portal and approval.', ['feature' => 'martial.admissions']),
            $i('martial.mat_hours_live', 'Mat hours', 'Training hours required for grading eligibility.', ['feature' => 'martial.mat_hours']),
            $i('martial.syllabus', 'Syllabus tracking', 'Per-rank syllabus items with instructor sign-off before grading.', ['dependsOn' => ['martial.belt_ranks']]),
            $i('martial.sparring_records', 'Sparring records', 'Sparring sessions and outcomes for instructor review.', ['dependsOn' => ['martial.belt_ranks']]),
            $i('martial.tournaments', 'Tournament management', 'Entries, categories by weight and rank, fees and results.', ['dependsOn' => ['finance.fees', 'martial.belt_ranks']]),
            $i('martial.weapons_curriculum', 'Weapons curriculum', 'Weapons forms tracked per rank where the style requires them.', ['dependsOn' => ['martial.syllabus']]),
            $i('martial.federation_registration', 'Federation registration', 'Federation membership numbers and renewal dates per student.', ['external' => 'Federation integrations are not available; records are manual']),
            $i('martial.uniform_stock', 'Uniform and belt stock', 'Gi and belt stock issued on admission or promotion.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('martial.safety_incidents', 'Safety incident log', 'Operational record of training incidents with follow-up actions; not a medical record.', []),
            $i('martial.instructor_lineage', 'Instructor lineage', 'Instructor rank and lineage records shown on certificates.', ['dependsOn' => ['staff.directory']]),
            $guardian('martial'),
        ],
        'cricket_sports' => [
            $i('cricket.batches', 'Coaching batches', 'Age and skill batches with coach assignment, capacity and schedule.', ['feature' => 'batches.management', 'foundation' => 'Shared batch management (/booking/batches) over training_batches and batch_members', 'dependsOn' => ['members.directory']]),
            $i('cricket.net_booking', 'Net and pitch booking', 'Time-slot booking for nets and pitches with conflict checks.', ['feature' => 'booking.resources', 'foundation' => 'Shared resource booking (/booking/resources) with overlap refusal and hourly pricing', 'dependsOn' => ['schedules.timetable']]),
            $i('cricket.skill_assessments', 'Skill assessments', 'Batting, bowling, fielding and fitness ratings by coaches over time.', ['dependsOn' => ['cricket.batches']]),
            $i('cricket.player_stats', 'Player statistics', 'Match statistics per player (runs, wickets, strike rate).', ['dependsOn' => ['cricket.matches']]),
            $i('cricket.matches', 'Match scheduling', 'Fixtures, venues, squads and results.', ['dependsOn' => ['cricket.batches']]),
            $i('cricket.team_selection', 'Team selection', 'Squad selection with availability and coach notes.', ['dependsOn' => ['cricket.matches']]),
            $i('cricket.fitness_testing', 'Fitness testing', 'Scheduled fitness tests (sprint, yo-yo) with history.', []),
            $i('cricket.kit', 'Kit management', 'Academy kit issue and return per player.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('cricket.tournaments', 'Tournament management', 'Tournament entries, fees and results.', ['dependsOn' => ['cricket.matches', 'finance.fees']]),
            $i('cricket.video_analysis', 'Video analysis notes', 'Coach notes against uploaded technique videos.', ['external' => 'Requires configured file storage sized for video']),
            $i('cricket.coach_certifications', 'Coach certifications', 'Coaching certificates and expiry reminders.', ['dependsOn' => ['staff.directory']]),
            $i('cricket.seasons', 'Seasons and terms', 'Season-based fee plans and batch rollover.', ['dependsOn' => ['cricket.batches', 'members.memberships']]),
            $guardian('cricket'),
        ],
        'football_basketball' => [
            $i('fb.batches', 'Training batches', 'Age-group batches with coach, capacity and schedule.', ['feature' => 'batches.management', 'foundation' => 'Shared batch management (/booking/batches) over training_batches and batch_members', 'dependsOn' => ['members.directory']]),
            $i('fb.court_booking', 'Court and pitch booking', 'Time-slot booking with conflict checks and hourly pricing.', ['feature' => 'booking.resources', 'foundation' => 'Shared resource booking (/booking/resources) with overlap refusal and hourly pricing', 'dependsOn' => ['schedules.timetable']]),
            $i('fb.squads', 'Squad management', 'Squads, positions and jersey numbers.', ['dependsOn' => ['fb.batches']]),
            $i('fb.fixtures', 'Match fixtures and results', 'Fixtures, venues, line-ups and results.', ['dependsOn' => ['fb.squads']]),
            $i('fb.player_stats', 'Player statistics', 'Goals, assists, points and minutes per player.', ['dependsOn' => ['fb.fixtures']]),
            $i('fb.skill_assessments', 'Skill assessments', 'Coach ratings for technical and tactical skills over time.', ['dependsOn' => ['fb.batches']]),
            $i('fb.drills_library', 'Drills library', 'Training drills reused in session plans.', []),
            $i('fb.availability_log', 'Player availability log', 'Operational availability (injured, unavailable) for selection; not a medical record.', ['dependsOn' => ['fb.squads']]),
            $i('fb.kit', 'Kit management', 'Kit issue, sizes and returns.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('fb.tournaments', 'Tournament management', 'Tournament entries, brackets and results.', ['dependsOn' => ['fb.fixtures', 'finance.fees']]),
            $i('fb.league_registration', 'League registration', 'League registration records and player cards.', ['external' => 'League integrations are not available; records are manual']),
            $i('fb.seasons', 'Seasons and terms', 'Season-based fee plans and batch rollover.', ['dependsOn' => ['fb.batches', 'members.memberships']]),
            $guardian('fb'),
        ],
        'personal_training' => [
            $i('ptcat.client_progress', 'Client progress tracking', 'Measurements, goals and milestones per client over time.', ['foundation' => 'PT member profiles and BMI records', 'dependsOn' => ['pt.sessions']]),
            $i('ptcat.exercise_library', 'Exercise library', 'Trainer-managed exercises reused in programmes.', ['foundation' => 'PT workout plans store free-text exercises (pt.programmes)']),
            $i('ptcat.workout_logging', 'Workout logging', 'Clients and trainers log completed workouts against the programme.', ['dependsOn' => ['ptcat.exercise_library', 'pt.programmes']]),
            $i('ptcat.client_check_ins', 'Weekly client check-ins', 'Structured check-in forms reviewed by the trainer.', ['foundation' => 'dynamic forms (forms.builder)']),
            $i('ptcat.habit_tracking', 'Habit tracking', 'Daily habits (sleep, steps, water) self-reported by clients; not medical monitoring.', []),
            $i('ptcat.session_notes', 'Session notes', 'Private trainer notes per session.', ['dependsOn' => ['pt.sessions']]),
            $i('ptcat.online_coaching', 'Online coaching', 'Remote programmes with messaging and check-ins.', ['dependsOn' => ['ptcat.client_check_ins']]),
            $i('ptcat.assessments', 'Client assessments', 'Initial and periodic fitness assessments.', ['foundation' => 'BMI records']),
            $i('ptcat.self_booking', 'Client self-booking', 'Clients book sessions against published trainer availability.', ['foundation' => 'PT trainer availability (/pt/availability)', 'dependsOn' => ['pt.sessions']]),
            $i('ptcat.commission_rules', 'Commission rule variants', 'Tiered and per-package commission rules beyond flat trainer rates.', ['foundation' => 'trainer rates and settlements (pt.settlements)', 'dependsOn' => ['pt.settlements']]),
            $i('ptcat.nutrition_targets', 'Nutrition targets', 'Calorie and macro targets attached to diet plans; guidance only, not dietetic advice.', ['foundation' => 'PT diet plans (pt.programmes)']),
            $i('ptcat.transformation_reports', 'Transformation reports', 'Before and after summaries shared with client consent.', ['dependsOn' => ['ptcat.client_progress']]),
        ],
        'swimming' => [
            $i('swim.batches', 'Swimming batches', 'Batches by level and age with instructor-to-swimmer ratios.', ['feature' => 'batches.management', 'foundation' => 'Shared batch management (/booking/batches) over training_batches and batch_members', 'dependsOn' => ['members.directory']]),
            $i('swim.lane_booking', 'Lane booking', 'Lane and time-slot booking with capacity per lane.', ['feature' => 'booking.resources', 'foundation' => 'Shared resource booking (/booking/resources) with overlap refusal per lane', 'dependsOn' => ['schedules.timetable']]),
            $i('swim.levels', 'Level progression', 'Stroke levels with instructor-approved promotion.', ['foundation' => 'swimming level labels in business_categories.php (labels only)']),
            $i('swim.skill_assessments', 'Skill assessments', 'Stroke and distance assessments per swimmer.', ['dependsOn' => ['swim.levels']]),
            $i('swim.ratio_enforcement', 'Instructor ratio enforcement', 'Bookings refused when the instructor-to-swimmer ratio would be exceeded.', ['dependsOn' => ['swim.batches']]),
            $i('swim.lifeguard_certifications', 'Lifeguard certifications', 'Lifeguard and instructor certificates with expiry blocking rostering.', ['dependsOn' => ['staff.directory']]),
            $i('swim.pool_safety_checks', 'Pool safety checks', 'Opening checklists recorded by staff; a failed check is escalated to managers.', []),
            $i('swim.water_quality_log', 'Water quality log', 'Recorded chlorine and pH readings with out-of-range alerts; OxyFit does not certify regulatory compliance.', []),
            $i('swim.incident_log', 'Incident log', 'Operational incident records with follow-up actions; not a medical record.', []),
            $i('swim.competitions', 'Competition entries', 'Meet entries, events and times.', ['dependsOn' => ['swim.levels']]),
            $i('swim.kit', 'Swim kit stock', 'Caps, goggles and kit stock and sales.', ['foundation' => 'inventory items (inventory.stock)']),
            $i('swim.seasons', 'Terms and seasons', 'Term-based fee plans and batch rollover.', ['dependsOn' => ['swim.batches', 'members.memberships']]),
            $guardian('swim'),
        ],
    ];
}

/**
 * Full catalogue for one category: live registry features that apply to it, then category-specific items.
 * Live status is always read from the registry so the catalogue cannot overstate it.
 */
function oxyfitCategoryCatalogue(string $categoryId): array {
    $registry = oxyfitFeatureRegistry();
    $items = [];
    $linked = [];
    foreach (oxyfitCategorySpecificCatalogue()[$categoryId] ?? [] as $item) {
        if ($item['feature']) $linked[$item['feature']] = true;
    }
    foreach ($registry as $id => $f) {
        if (isset($linked[$id])) continue;
        if ($f['categories'] !== '*' && !in_array($categoryId, (array)$f['categories'], true)) continue;
        $items[] = ['id' => $id, 'name' => $f['name'], 'description' => $f['description'], 'module' => $f['module'], 'scope' => 'shared', 'feature' => $id, 'status' => $f['status'], 'entitlement' => oxyfitFeatureEntitlement($f, $categoryId), 'foundation' => '', 'dependsOn' => $f['dependencies'], 'external' => ''];
    }
    foreach (oxyfitCategorySpecificCatalogue()[$categoryId] ?? [] as $item) {
        $f = $item['feature'] ? ($registry[$item['feature']] ?? null) : null;
        $items[] = array_merge($item, [
            'module' => $f['module'] ?? 'category',
            'scope' => 'category',
            'status' => $f ? $f['status'] : $item['status'],
            'entitlement' => $f ? oxyfitFeatureEntitlement($f, $categoryId) : null,
        ]);
    }
    return $items;
}

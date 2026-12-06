<?php
/**
 * Admit Card Module – Shared Helpers
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../accounting/helpers.php';

// ── Due-amount threshold ──────────────────────────────────────────────────────
const AC_DUE_THRESHOLD = 500.0;

// ── Permission helpers ────────────────────────────────────────────────────────

function ac_can_view(): bool
{
    return is_super_admin() || can_access('admit-card');
}

function ac_can_create(): bool
{
    return is_super_admin() || can_access('admit-card', 'can_create');
}

function ac_can_edit(): bool
{
    return is_super_admin() || can_access('admit-card', 'can_edit');
}

function ac_can_delete(): bool
{
    return is_super_admin() || can_access('admit-card', 'can_delete');
}

/**
 * Department scope for the admit-card module.
 * Returns null  → unrestricted (all departments allowed).
 * Returns int[] → only those dept_ids are allowed.
 *
 * Starts from the global get_dept_scope(). When no explicit scope is
 * configured (null → unrestricted) and the user is a FACULTY member
 * (faculty_profiles / dept_faculty), they are still limited to their own
 * department(s) so they never see, create or edit other departments'
 * admit cards.
 */
function ac_dept_scope(): ?array
{
    if (is_super_admin()) return null;
    $user = auth_user();
    if (!$user) return [];

    static $cached = '__unset__';
    if ($cached !== '__unset__') return $cached;

    $scope = get_dept_scope();
    if ($scope !== null) { $cached = $scope; return $cached; }

    $uid       = (int)$user['id'];
    $own_depts = [];
    $is_fac    = false;
    try {
        $st = db()->prepare('SELECT dept_id FROM faculty_profiles WHERE user_id = ?');
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            $is_fac = true;
            if ($r['dept_id'] !== null) $own_depts[] = (int)$r['dept_id'];
        }
    } catch (Throwable $e) {}
    try {
        $st = db()->prepare('SELECT dept_id FROM dept_faculty WHERE user_id = ? AND is_active = 1');
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            $is_fac = true;
            if ($r['dept_id'] !== null) $own_depts[] = (int)$r['dept_id'];
        }
    } catch (Throwable $e) {}

    // Non-faculty staff without an explicit scope stay unrestricted.
    $cached = $is_fac ? array_values(array_unique($own_depts)) : null;
    return $cached;
}

/** Whether the current user may work with admit cards of the given department. */
function ac_can_access_card_dept(int $dept_id): bool
{
    $scope = ac_dept_scope();
    return $scope === null || in_array($dept_id, $scope, true);
}

// ── Fetch a single admit card with dept/program/batch joins ───────────────────

function ac_get_card(int $id): array|false
{
    $stmt = db()->prepare(
        'SELECT ac.*,
                d.name           AS dept_name,
                d.code           AS dept_code,
                d.faculty_label  AS dept_faculty_label,
                p.program_name,
                b.name           AS batch_name_db,
                u.full_name      AS created_by_name
         FROM ac_admit_cards ac
         JOIN dept_departments         d ON d.id = ac.dept_id
         JOIN dept_academic_programs   p ON p.id = ac.program_id
         LEFT JOIN student_batches     b ON b.id = ac.batch_id
         LEFT JOIN users               u ON u.id = ac.created_by
         WHERE ac.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch();
}

// ── Fetch courses for an admit card ──────────────────────────────────────────

function ac_get_courses(int $admit_card_id): array
{
    $stmt = db()->prepare(
        'SELECT * FROM ac_admit_card_courses
         WHERE admit_card_id = ?
         ORDER BY sort_order ASC, id ASC'
    );
    $stmt->execute([$admit_card_id]);
    return $stmt->fetchAll();
}

// ── Check if a student has an override ───────────────────────────────────────

function ac_has_override(int $admit_card_id, int $student_id): bool
{
    $stmt = db()->prepare(
        'SELECT 1 FROM ac_student_overrides
         WHERE admit_card_id = ? AND student_id = ?
         LIMIT 1'
    );
    $stmt->execute([$admit_card_id, $student_id]);
    return $stmt->fetchColumn() !== false;
}

// ── Exam-routine linkage (see admin/admit-card-routine-link.sql) ─────────────

/** Routine linked to a card, or 0 (also 0 when the column doesn't exist yet). */
function ac_card_routine_id(int $admit_card_id): int
{
    try {
        $st = db()->prepare('SELECT routine_id FROM ac_admit_cards WHERE id = ?');
        $st->execute([$admit_card_id]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Exam behind a card (via its linked routine), or 0. */
function ac_card_exam_id(int $admit_card_id): int
{
    $rid = ac_card_routine_id($admit_card_id);
    if ($rid <= 0) return 0;
    try {
        $st = db()->prepare('SELECT exam_id FROM exam_routines WHERE id = ?');
        $st->execute([$rid]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Academic-intake labels of the offers behind a card: the offers its course
 * rows point at (via co_offer_subjects) plus its linked routine's intake.
 * One semester label ("Fall 2026") covers offers of SEVERAL study years
 * ("4th Year 3rd Semester", "3rd Year 3rd Semester", …), so the intake is
 * the only field that tells the card's own offers apart from the rest of
 * the exam. Returns [] when nothing is linked (older / manual cards).
 *
 * @return string[]
 */
function ac_card_intakes(int $admit_card_id): array
{
    $intakes = [];
    try {
        $st = db()->prepare(
            'SELECT DISTINCT o.academic_intake
               FROM ac_admit_card_courses cc
               JOIN co_offer_subjects cos ON cos.id = cc.offer_subject_id
               JOIN co_offers o           ON o.id  = cos.offer_id
              WHERE cc.admit_card_id = ?'
        );
        $st->execute([$admit_card_id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
            if (trim((string)$v) !== '') $intakes[] = (string)$v;
        }
    } catch (Throwable $e) {
        // offer linkage unavailable — fall through to the routine's intake
    }

    $rid = ac_card_routine_id($admit_card_id);
    if ($rid > 0) {
        try {
            $st = db()->prepare('SELECT academic_intake FROM exam_routines WHERE id = ?');
            $st->execute([$rid]);
            $v = (string)$st->fetchColumn();
            if (trim($v) !== '') $intakes[] = $v;
        } catch (Throwable $e) {
            // column missing on older deployments
        }
    }

    return array_values(array_unique($intakes));
}

/**
 * Student-centric course resolution for an exam.
 *
 * WHAT the student sits comes from the course-offer registrations (the
 * single source of truth for enrollment); WHEN comes from the exam's
 * routine items:
 *   1. a routine item pointing at the student's exact offer subject wins
 *      (it carries the student's own shift / section / date / time);
 *   2. otherwise, among routine items with the same course code, the item
 *      whose offer matches the student's SHIFT and BATCH is preferred,
 *      then shift only, then batch only, then the first item;
 *   3. a registered course with no routine item in this exam is omitted
 *      (it is not part of this exam).
 *
 * When $semester is given (the admit card's semester), only routine items
 * of routines with that semester are considered — so a student enrolled in
 * several semesters gets ONLY the courses of the card's semester, not the
 * whole exam. If no routine of the exam carries that semester label the
 * filter is skipped (fail open) so older data keeps working.
 *
 * When $intakes is given (the card's academic intakes — ac_card_intakes()),
 * routine items are further limited to routines of those intakes. One
 * semester label spans offers of several study years (a "Fall 2026" exam
 * has both "4th Year 3rd Semester" and "3rd Year 3rd Semester" routines),
 * so without this a retake registration in another year's offer would print
 * on this card even though the card does not offer that course. Like the
 * semester, the filter fails open when none of the exam's routines carries
 * one of those intake labels. Both labels also fall back to the item's
 * OFFER when the routine row was saved without them. The course-code
 * fallback (2.) is denied to registrations whose own offer belongs to a
 * different SEMESTER than the card (a course already passed in a past
 * semester must not reappear just because another batch is offered it
 * now), and — when the course identity cannot be confirmed by name — to
 * registrations of a different intake as well.
 */
function ac_resolve_student_courses(int $exam_id, int $student_id, string $semester = '', array $intakes = []): array
{
    require_once __DIR__ . '/../exam-routine/helpers.php';

    $norm = static fn($s) => strtolower((string)preg_replace('/[^a-z0-9]+/i', '', (string)$s));

    try {
        // The student's registrations with their offer context.
        $st = db()->prepare(
            'SELECT r.offer_subject_id, o.batch_id, o.shift, o.section,
                    o.semester AS reg_semester, o.academic_intake AS reg_intake,
                    c.course_code, c.course_name
               FROM co_registrations r
               JOIN co_offer_subjects cos ON cos.id = r.offer_subject_id
               JOIN co_offers o           ON o.id  = cos.offer_id
               JOIN course_curriculum c   ON c.id  = cos.curriculum_id
              WHERE r.student_id = ?'
        );
        $st->execute([$student_id]);
        $regs = $st->fetchAll();
        if (!$regs) return [];

        // The exam's routine items with their offer context.
        $it = db()->prepare(
            'SELECT i.offer_subject_id, i.course_code, i.course_title,
                    i.exam_date, i.start_time, i.end_time,
                    o.batch_id AS item_batch_id, o.shift AS item_shift,
                    o.semester AS item_offer_semester,
                    o.academic_intake AS item_offer_intake,
                    rt.semester AS routine_semester,
                    rt.academic_intake AS routine_intake
               FROM exam_routine_items i
               JOIN exam_routines rt      ON rt.id  = i.routine_id
          LEFT JOIN co_offer_subjects cos ON cos.id = i.offer_subject_id
          LEFT JOIN co_offers o           ON o.id   = cos.offer_id
              WHERE rt.exam_id = ?'
        );
        $it->execute([$exam_id]);
        $items = $it->fetchAll();
    } catch (Throwable $e) {
        return [];
    }

    // Effective semester / intake of a routine item: the routine's own label,
    // falling back to the label of the course offer the item points at —
    // older routines were saved before these columns were populated, and the
    // offer label is just as authoritative (routines are built per offer).
    $item_sem = static function ($i) use ($norm) {
        $v = (string)($i['routine_semester'] ?? '');
        if (trim($v) === '') $v = (string)($i['item_offer_semester'] ?? '');
        return $norm($v);
    };
    $item_intake = static function ($i) use ($norm) {
        $v = (string)($i['routine_intake'] ?? '');
        if (trim($v) === '') $v = (string)($i['item_offer_intake'] ?? '');
        return $norm($v);
    };

    // Keep only routine items of the card's semester — an exam spans many
    // routines (one per offer / semester), and without this a student who
    // is enrolled in several semesters would get ALL of them on one card.
    // The filter only applies when the exam really has a routine with that
    // semester label (fail open on label mismatches / legacy data).
    $sem_key     = $norm($semester);
    $sem_applied = false;
    if ($sem_key !== '') {
        $has_sem = false;
        foreach ($items as $i) {
            if ($item_sem($i) === $sem_key) { $has_sem = true; break; }
        }
        if ($has_sem) {
            $sem_applied = true;
            $items = array_values(array_filter(
                $items,
                static fn($i) => $item_sem($i) === $sem_key
            ));
        }
    }

    // Within the semester, keep only routine items of the card's own
    // academic intakes — "Fall 2026" spans offers of several study years,
    // and a same-code item of another year's offer must never piggyback
    // onto this card via the code fallback. Items the student is EXACTLY
    // registered in (by offer subject) are exempt: a student may genuinely
    // take a course with another batch (a retake / carry course), and that
    // registration must still print on their card. Fail open (like the
    // semester filter) when none of the remaining routines carries a label.
    $reg_osids = [];
    foreach ($regs as $r) {
        $o = (int)($r['offer_subject_id'] ?? 0);
        if ($o > 0) $reg_osids[$o] = true;
    }
    $intake_keys    = array_values(array_unique(array_filter(array_map($norm, $intakes))));
    $intake_applied = false;
    if ($intake_keys) {
        $has_intake = false;
        foreach ($items as $i) {
            if (in_array($item_intake($i), $intake_keys, true)) {
                $has_intake = true;
                break;
            }
        }
        if ($has_intake) {
            $intake_applied = true;
            $items = array_values(array_filter(
                $items,
                static fn($i) => in_array($item_intake($i), $intake_keys, true)
                    || isset($reg_osids[(int)($i['offer_subject_id'] ?? 0)])
            ));
        }
    }

    $by_osid = [];
    $by_code = [];
    foreach ($items as $i) {
        $osid = (int)($i['offer_subject_id'] ?? 0);
        if ($osid > 0 && !isset($by_osid[$osid])) $by_osid[$osid] = $i;
        $ck = $norm((string)$i['course_code']);
        if ($ck !== '') $by_code[$ck][] = $i;
    }

    // Registrations with an exact routine item first, so a code-level
    // fallback of another registration can never shadow an exact match.
    usort($regs, static fn($a, $b) =>
        (int)isset($by_osid[(int)$b['offer_subject_id']]) <=> (int)isset($by_osid[(int)$a['offer_subject_id']]));

    $out  = [];
    $seen = [];
    foreach ($regs as $r) {
        $ck = $norm((string)$r['course_code']);
        if ($ck === '' || isset($seen[$ck])) continue;

        $item = $by_osid[(int)$r['offer_subject_id']] ?? null;
        if (!$item && !empty($by_code[$ck])) {
            // Code-level fallback. Course codes are reused across study
            // years (e.g. "EEE-4103" is VLSI Circuits in one curriculum and
            // Power System II in another), so a same-code routine item is
            // only trusted when it is really the SAME course. The course
            // NAME decides that: when both sides carry a name, identical
            // names mean the same actual course, while different names mean
            // a code collision and are never bridged. Even for the same
            // course, the REGISTRATION must belong to the card's semester:
            // a genuine retake taken with another batch sits on a NEW
            // registration in a same-semester offer (so it still bridges
            // despite the different batch / intake), whereas an old
            // registration of a PAST semester (a course already passed)
            // must not piggyback onto another batch's routine item just
            // because that batch is offered the course this semester.
            // Blank labels fail open — legacy data.
            $sem_ok = true;
            if ($sem_applied) {
                $rs = $norm((string)($r['reg_semester'] ?? ''));
                if ($rs !== '' && $rs !== $sem_key) $sem_ok = false;
            }
            $reg_name = $norm((string)($r['course_name'] ?? ''));
            $same     = [];
            $unknown  = [];
            foreach ($by_code[$ck] as $cand) {
                $cn = $norm((string)($cand['course_title'] ?? ''));
                if ($reg_name !== '' && $cn !== '') {
                    if ($cn === $reg_name) $same[] = $cand;
                } else {
                    $unknown[] = $cand;
                }
            }
            $pool = $sem_ok ? $same : [];
            if (!$pool && $unknown && $sem_ok) {
                $ok = true;
                if ($intake_applied) {
                    $ri = $norm((string)($r['reg_intake'] ?? ''));
                    if ($ri !== '' && !in_array($ri, $intake_keys, true)) $ok = false;
                }
                if ($ok) $pool = $unknown;
            }
            // Several offers (sections / shifts / batches) may carry this
            // course with different dates — prefer shift + batch matches.
            $best = null;
            $best_score = -1;
            foreach ($pool as $cand) {
                $score = 0;
                $cs = $norm((string)($cand['item_shift'] ?? ''));
                if ($cs !== '' && $cs === $norm((string)($r['shift'] ?? ''))) $score += 2;
                $cb = (int)($cand['item_batch_id'] ?? 0);
                if ($cb > 0 && $cb === (int)($r['batch_id'] ?? 0)) $score += 1;
                if ($score > $best_score) { $best = $cand; $best_score = $score; }
            }
            $item = $best;
        }
        if (!$item) continue; // course is not part of this exam
        $seen[$ck] = true;

        $slot = trim(er_fmt_time($item['start_time'] ?? null)
            . (($item['end_time'] ?? null) ? ' - ' . er_fmt_time($item['end_time']) : ''));
        $out[] = [
            'offer_subject_id' => (int)$r['offer_subject_id'],
            'course_code'      => (string)$r['course_code'],
            'course_title'     => (string)(($item['course_title'] ?? '') !== '' ? $item['course_title'] : $r['course_name']),
            'exam_date'        => (string)($item['exam_date'] ?? '') ?: null,
            'time_slot'        => $slot !== '' ? $slot : null,
            'section'          => trim((string)((($r['section'] ?? '') !== '') ? $r['section'] : ($r['shift'] ?? ''))) ?: null,
        ];
    }

    usort($out, static function ($a, $b) {
        $da  = (string)($a['exam_date'] ?? '');
        $dbv = (string)($b['exam_date'] ?? '');
        if ($da === $dbv) return 0;
        if ($da === '')  return 1;
        if ($dbv === '') return -1;
        return strcmp($da, $dbv);
    });

    return $out;
}

/**
 * Is the student registered in at least one course of the routine?
 * Matches by offer subject first, then by course code — the student may be
 * registered for the same course through a different offer / section than
 * the one the routine row points at.
 */
function ac_is_enrolled_in_routine(int $routine_id, int $student_id): bool
{
    try {
        $st = db()->prepare(
            'SELECT 1
               FROM exam_routine_items i
               JOIN co_offer_subjects ros ON ros.id = i.offer_subject_id
               JOIN course_curriculum rc  ON rc.id = ros.curriculum_id
               JOIN co_registrations r    ON r.student_id = ?
               JOIN co_offer_subjects ss  ON ss.id = r.offer_subject_id
               JOIN course_curriculum sc  ON sc.id = ss.curriculum_id
              WHERE i.routine_id = ?
                AND (r.offer_subject_id = i.offer_subject_id
                     OR sc.course_code = rc.course_code)
              LIMIT 1'
        );
        $st->execute([$student_id, $routine_id]);
        return $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return true; // fail open if routine tables are unavailable
    }
}

/**
 * Courses of a card for one student. For routine-linked cards the list is
 * filtered to the courses the student actually registered for; manually
 * added rows (no offer_subject_id) are always kept.
 */
function ac_get_courses_for_student(int $admit_card_id, int $student_id): array
{
    $courses = ac_get_courses($admit_card_id);
    // Student-filtering applies to routine-linked cards AND to cards whose
    // rows point at course-offer subjects (cards built by the generator in
    // create.php) — each student only sees the courses they registered in.
    $linked = ac_card_routine_id($admit_card_id) > 0;
    if (!$linked) {
        foreach ($courses as $c) {
            if ((int)($c['offer_subject_id'] ?? 0) > 0) { $linked = true; break; }
        }
    }
    if (!$linked) return $courses;

    $codeKey = static fn($s) => strtolower((string)preg_replace('/[^a-z0-9]+/i', '', (string)$s));

    try {
        $st = db()->prepare('SELECT offer_subject_id FROM co_registrations WHERE student_id = ?');
        $st->execute([$student_id]);
        $reg = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        // Course codes the student is registered in — the registration may
        // sit on a different offer / section than the offer subject the
        // admit-card row points at, so codes are matched as a fallback.
        $cst = db()->prepare(
            'SELECT c.course_code
               FROM co_registrations r
               JOIN co_offer_subjects cos ON cos.id = r.offer_subject_id
               JOIN course_curriculum c   ON c.id  = cos.curriculum_id
              WHERE r.student_id = ?'
        );
        $cst->execute([$student_id]);
        $reg_codes = array_values(array_unique(array_filter(
            array_map($codeKey, $cst->fetchAll(PDO::FETCH_COLUMN))
        )));
    } catch (Throwable $e) {
        return $courses;
    }

    $filtered = array_values(array_filter($courses, function ($c) use ($reg, $reg_codes, $codeKey) {
        $osid = (int)($c['offer_subject_id'] ?? 0);
        if ($osid <= 0 || in_array($osid, $reg, true)) return true;
        $ck = $codeKey($c['course_code'] ?? '');
        return $ck !== '' && in_array($ck, $reg_codes, true);
    }));
    return $filtered ?: $courses;
}

/**
 * Merged course list for one student: the card's own courses PLUS the
 * student's registered courses from SIBLING cards.
 *
 * Bulk creation makes one admit card per exam routine, and routines are
 * stored one per course offer — so one exam's subjects may be scattered
 * across several cards of the same exam + semester + dept + program
 * (+ batch). This merges the student's courses from all those sibling
 * cards so a single card / PDF lists every subject, deduplicated by
 * course code and ordered by exam date.
 */
function ac_get_merged_courses_for_student(int $admit_card_id, int $student_id): array
{
    // Rebuilt (student-centric): for exam-linked cards the course list is
    // resolved directly from the student's course-offer registrations
    // matched against the exam's routine items — see
    // ac_resolve_student_courses(). The legacy card/sibling merge below
    // only runs for cards that cannot be tied to an exam.
    $exam_id = ac_card_exam_id($admit_card_id);
    if ($exam_id > 0) {
        $card_row = ac_get_card($admit_card_id);
        $resolved = ac_resolve_student_courses(
            $exam_id,
            $student_id,
            (string)($card_row['semester'] ?? ''),
            ac_card_intakes($admit_card_id)
        );
        if ($resolved) return $resolved;
    }

    $courses = ac_get_courses_for_student($admit_card_id, $student_id);

    $card = ac_get_card($admit_card_id);
    if (!$card) return $courses;

    $norm = static fn($s) => strtolower((string)preg_replace('/[^a-z0-9]+/i', '', (string)$s));

    // Sibling cards: every other ACTIVE card with the same normalised exam
    // name. Department, program, semester and batch are deliberately NOT
    // compared: students register for courses in offers of other batches
    // (retakes — see course-offer/registrations.php), evening students often
    // sit under a separate program record, and service courses (Bangla,
    // Math, …) are offered under other departments — all of which produce
    // cards with different dept / program / batch / semester values.
    // Merging across them is safe because a sibling course is only added
    // when the student is actually registered in it (see below).
    try {
        $st = db()->prepare(
            'SELECT id, exam_name FROM ac_admit_cards
              WHERE is_active = 1 AND id <> ?'
        );
        $st->execute([$admit_card_id]);
        $siblings = [];
        foreach ($st->fetchAll() as $c) {
            if ($norm($c['exam_name']) !== $norm($card['exam_name'])) continue;
            $siblings[] = (int)$c['id'];
        }
    } catch (Throwable $e) {
        return $courses;
    }
    // The student's registrations: offer_subject_id => normalised course
    // code. The merge is built FROM the registrations (student-centric),
    // so a row from another shift / section can never replace the row of
    // the offer subject the student is actually registered in.
    $codeKey = static fn($s) => strtolower((string)preg_replace('/[^a-z0-9]+/i', '', (string)$s));
    try {
        $st = db()->prepare(
            'SELECT r.offer_subject_id, c.course_code, c.course_name,
                    o.semester AS reg_semester
               FROM co_registrations r
               JOIN co_offer_subjects cos ON cos.id = r.offer_subject_id
               JOIN co_offers o           ON o.id  = cos.offer_id
               JOIN course_curriculum c   ON c.id  = cos.curriculum_id
              WHERE r.student_id = ?'
        );
        $st->execute([$student_id]);
        $reg      = [];
        $reg_sem  = [];
        $reg_name = [];
        foreach ($st->fetchAll() as $r) {
            $osid            = (int)$r['offer_subject_id'];
            $reg[$osid]      = $codeKey((string)$r['course_code']);
            $reg_sem[$osid]  = $norm((string)($r['reg_semester'] ?? ''));
            $reg_name[$osid] = $norm((string)($r['course_name'] ?? ''));
        }
    } catch (Throwable $e) {
        return $courses;
    }
    if (!$reg) return $courses;

    // Every course row of this exam's cards — the shown card first so its
    // rows win ties in the code-fallback pass.
    $all = [];
    foreach (array_merge([$admit_card_id], $siblings) as $cid) {
        foreach (ac_get_courses($cid) as $c) $all[] = $c;
    }

    $picked        = [];
    $covered_codes = [];

    // Pass 1 — EXACT matches: card rows pointing at the very offer subject
    // the student registered in. These carry the student's own shift /
    // section, date and time, so they always win over same-code rows of
    // other sections.
    foreach ($all as $c) {
        $osid = (int)($c['offer_subject_id'] ?? 0);
        if ($osid <= 0 || !isset($reg[$osid])) continue;
        $ck = $codeKey($c['course_code'] ?? '') ?: $reg[$osid];
        if ($ck !== '' && isset($covered_codes[$ck])) continue;
        if ($ck !== '') $covered_codes[$ck] = true;
        $picked[] = $c;
    }

    // Shift of every offer subject involved (student registrations + card
    // rows). The code fallback must not show a row of ANOTHER shift: a Day
    // row carries the Day exam date / time, which is wrong (and dangerous)
    // on an Evening student's admit card.
    $shift_of = [];
    try {
        $ids = array_keys($reg);
        foreach ($all as $c) {
            $osid = (int)($c['offer_subject_id'] ?? 0);
            if ($osid > 0) $ids[] = $osid;
        }
        $ids = array_values(array_unique($ids));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = db()->prepare(
                "SELECT cos.id, o.shift
                   FROM co_offer_subjects cos
                   JOIN co_offers o ON o.id = cos.offer_id
                  WHERE cos.id IN ($ph)"
            );
            $st->execute($ids);
            foreach ($st->fetchAll() as $r) {
                $shift_of[(int)$r['id']] = $norm((string)($r['shift'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        // shift unknown — the fallback stays shift-agnostic
    }

    // Pass 2 — code fallback: registered courses that have NO exact card
    // row (e.g. the routine was built from another section's offer). Take
    // the first card row with the same course code AND a compatible shift
    // (same shift as the offer the student registered in, or unknown).
    // Course codes are reused across study years (e.g. "EEE-4103" is VLSI
    // Circuits in one curriculum and Power System II in another), so a
    // same-code row is only trusted when it is really the SAME course.
    // The course NAME decides that: when both sides carry a name,
    // identical names mean the same actual course while different names
    // mean a code collision and are never bridged. Even for the same
    // course the REGISTRATION must belong to the card's semester: a
    // genuine retake sits on a NEW registration in a same-semester offer
    // of another batch (which still bridges), whereas an old registration
    // of a PAST semester — a course already passed — must not piggyback
    // onto another batch's card row. Blank labels fail open — legacy
    // offers / cards.
    $card_sem = $norm((string)($card['semester'] ?? ''));
    foreach ($reg as $osid => $ck) {
        if ($ck === '' || isset($covered_codes[$ck])) continue;
        $rn   = $reg_name[$osid] ?? '';
        $rs   = $reg_sem[$osid] ?? '';
        if ($card_sem !== '' && $rs !== '' && $rs !== $card_sem) continue;
        $want = $shift_of[$osid] ?? '';
        foreach ($all as $c) {
            if ($codeKey($c['course_code'] ?? '') !== $ck) continue;
            $cn = $norm((string)($c['course_title'] ?? ''));
            if ($rn !== '' && $cn !== '' && $cn !== $rn) {
                continue; // same code, different course
            }
            $row_shift = $shift_of[(int)($c['offer_subject_id'] ?? 0)] ?? '';
            if ($want !== '' && $row_shift !== '' && $row_shift !== $want) continue;
            $covered_codes[$ck] = true;
            $picked[] = $c;
            break;
        }
    }

    // Pass 3 — manually added rows of the shown card (no offer-subject
    // link) are kept: they were put on the card intentionally.
    foreach (ac_get_courses($admit_card_id) as $c) {
        if ((int)($c['offer_subject_id'] ?? 0) > 0) continue;
        $ck = $codeKey($c['course_code'] ?? '') ?: $norm((string)($c['course_title'] ?? ''));
        if ($ck !== '' && isset($covered_codes[$ck])) continue;
        if ($ck !== '') $covered_codes[$ck] = true;
        $picked[] = $c;
    }

    if (!$picked) return $courses; // fail open — never blank out the card

    // Order by exam date (undated rows last); rows of the same date keep
    // their original relative order.
    usort($picked, static function ($a, $b) {
        $da = (string)($a['exam_date'] ?? '');
        $dbv = (string)($b['exam_date'] ?? '');
        if ($da === $dbv) return 0;
        if ($da === '')  return 1;
        if ($dbv === '') return -1;
        return strcmp($da, $dbv);
    });

    return $picked;
}

// ── Get or create a unique QR token for a student+card combination ────────────

function ac_get_or_create_token(int $admit_card_id, int $student_id): string
{
    $db = db();
    $stmt = $db->prepare(
        'SELECT token FROM ac_student_tokens
         WHERE admit_card_id = ? AND student_id = ?
         LIMIT 1'
    );
    $stmt->execute([$admit_card_id, $student_id]);
    $row = $stmt->fetch();
    if ($row) {
        return $row['token'];
    }

    $token = bin2hex(random_bytes(32));
    $db->prepare(
        'INSERT INTO ac_student_tokens (admit_card_id, student_id, token)
         VALUES (?, ?, ?)'
    )->execute([$admit_card_id, $student_id, $token]);

    return $token;
}

// ── Check whether a student can access/download an admit card ─────────────────

function ac_student_has_subject_enrollment(int $student_id): bool
{
    $st = db()->prepare('SELECT 1 FROM co_registrations WHERE student_id = ? LIMIT 1');
    $st->execute([$student_id]);
    return (bool)$st->fetchColumn();
}

/**
 * Returns:
 *   ['allowed' => true]
 *   ['allowed' => false, 'due' => float, 'reason' => string]
 */
function ac_check_access(int $admit_card_id, int $student_id): array
{
    if (!ac_student_has_subject_enrollment($student_id)) {
        return [
            'allowed' => false,
            'due'     => 0.0,
            'reason'  => 'You are not enrolled in any subject. Please contact your department office.',
        ];
    }

    // Exam-linked cards: only students actually enrolled (registered) in
    // at least one course of the card's EXAM may access the card, scoped to
    // the card's semester so an enrollment in another semester of the same
    // exam does not grant access to (or print on) this card.
    $exam_id    = ac_card_exam_id($admit_card_id);
    $routine_id = ac_card_routine_id($admit_card_id);
    if ($exam_id > 0) {
        $card_row = ac_get_card($admit_card_id);
        if (!ac_resolve_student_courses($exam_id, $student_id, (string)($card_row['semester'] ?? ''), ac_card_intakes($admit_card_id))) {
            return [
                'allowed' => false,
                'due'     => 0.0,
                'reason'  => 'You are not enrolled in any course of this exam. Please contact your department office.',
            ];
        }
    } elseif ($routine_id > 0 && !ac_is_enrolled_in_routine($routine_id, $student_id)) {
        return [
            'allowed' => false,
            'due'     => 0.0,
            'reason'  => 'You are not enrolled in any course of this exam routine. Please contact your department office.',
        ];
    }

    // Overrides bypass the due check, not the enrollment requirements above.
    if (ac_has_override($admit_card_id, $student_id)) {
        return ['allowed' => true];
    }

    // Find the student's package and compute outstanding balance
    $pkg_stmt = db()->prepare(
        'SELECT id FROM sfp_packages WHERE student_id = ? ORDER BY id DESC LIMIT 1'
    );
    $pkg_stmt->execute([$student_id]);
    $pkg_row = $pkg_stmt->fetch();

    $due = 0.0;
    if ($pkg_row) {
        // The one-time Project Fee is NOT counted for the admit card rule:
        // an unpaid Project Fee never blocks the download (it still shows as
        // a due everywhere else).
        $due = acc_outstanding_through_current_month((int)$pkg_row['id'], true);
    }

    if ($due > AC_DUE_THRESHOLD) {
        return [
            'allowed' => false,
            'due'     => $due,
            'reason'  => sprintf(
                'You have a due of ৳%s as of today (allowed limit: ৳%s). Please clear your dues to download your admit card.',
                number_format($due, 2),
                number_format(AC_DUE_THRESHOLD, 0)
            ),
        ];
    }

    return ['allowed' => true];
}

// ── Card-level download eligibility (due as of today ≤ AC_DUE_THRESHOLD) ─────

/**
 * Active students covered by an admit card.
 * Cards whose course rows are linked to course-offer subjects count the
 * registered students of those subjects; manual / bulk cards fall back to
 * active, enrolled students of the card's dept + program (+ batch when set).
 *
 * @return int[]
 */
function ac_card_student_ids(int $admit_card_id): array
{
    $db = db();

    $has_subject_col = false;
    try { $db->query('SELECT offer_subject_id FROM ac_admit_card_courses LIMIT 1'); $has_subject_col = true; } catch (Throwable $e) {}

    if ($has_subject_col) {
        $chk = $db->prepare('SELECT 1 FROM ac_admit_card_courses WHERE admit_card_id = ? AND offer_subject_id IS NOT NULL LIMIT 1');
        $chk->execute([$admit_card_id]);
        if ($chk->fetchColumn()) {
            $st = $db->prepare(
                "SELECT DISTINCT r.student_id
                   FROM ac_admit_card_courses cc
                   JOIN co_registrations r ON r.offer_subject_id = cc.offer_subject_id
                   JOIN students s ON s.id = r.student_id
                  WHERE cc.admit_card_id = ? AND s.status = 'Active'"
            );
            $st->execute([$admit_card_id]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
    }

    $st = $db->prepare('SELECT dept_id, program_id, batch_id FROM ac_admit_cards WHERE id = ?');
    $st->execute([$admit_card_id]);
    $card = $st->fetch();
    if (!$card) return [];

    $sql    = "SELECT s.id FROM students s
                WHERE s.dept_id = ? AND s.program_id = ? AND s.status = 'Active'
                  AND EXISTS (SELECT 1 FROM co_registrations r WHERE r.student_id = s.id)";
    $params = [(int)$card['dept_id'], (int)$card['program_id']];
    if (!empty($card['batch_id'])) { $sql .= ' AND s.batch_id = ?'; $params[] = (int)$card['batch_id']; }
    $st = $db->prepare($sql);
    $st->execute($params);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Outstanding due of a student as of TODAY (fees fallen due through the
 * current month, minus payments). Cached per request — the index page asks
 * for the same student across several cards (retakes, sibling cards).
 */
function ac_student_due_today(int $student_id): float
{
    static $cache = [];
    if (array_key_exists($student_id, $cache)) return $cache[$student_id];

    $st = db()->prepare('SELECT id FROM sfp_packages WHERE student_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$student_id]);
    $pkg_id = (int)$st->fetchColumn();

    return $cache[$student_id] = $pkg_id > 0 ? acc_outstanding_through_current_month($pkg_id) : 0.0;
}

/**
 * Due used by the admit-card DOWNLOAD rule: same as ac_student_due_today()
 * but WITHOUT the one-time Project Fee. Must match ac_check_access(). Do not
 * use for due lists / reports of what a student owes (those keep the Project
 * Fee). Cached per request.
 */
function ac_student_download_due(int $student_id): float
{
    static $cache = [];
    if (array_key_exists($student_id, $cache)) return $cache[$student_id];

    $st = db()->prepare('SELECT id FROM sfp_packages WHERE student_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$student_id]);
    $pkg_id = (int)$st->fetchColumn();

    return $cache[$student_id] = $pkg_id > 0 ? acc_outstanding_through_current_month($pkg_id, true) : 0.0;
}

/**
 * Download-eligibility summary of an admit card, using the exact rule of
 * ac_check_access(): a due as of today (excluding the one-time Project Fee)
 * up to AC_DUE_THRESHOLD (৳500) is OK (eligible to download); more than that
 * blocks the download. Students
 * with an admin override always count as eligible.
 *
 * @return array{total:int, eligible:int, blocked:int}
 */
function ac_card_eligibility_summary(int $admit_card_id): array
{
    $ids = ac_card_student_ids($admit_card_id);
    if (!$ids) return ['total' => 0, 'eligible' => 0, 'blocked' => 0];

    $ov = [];
    try {
        $st = db()->prepare('SELECT student_id FROM ac_student_overrides WHERE admit_card_id = ?');
        $st->execute([$admit_card_id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) $ov[(int)$sid] = true;
    } catch (Throwable $e) {
        // overrides unavailable — eligibility falls back to the due check only
    }

    $eligible = 0;
    foreach ($ids as $sid) {
        if (isset($ov[$sid]) || ac_student_download_due($sid) <= AC_DUE_THRESHOLD) $eligible++;
    }
    return ['total' => count($ids), 'eligible' => $eligible, 'blocked' => count($ids) - $eligible];
}

// ── Generate QR code as base64 data URI ──────────────────────────────────────
// Uses a temp file to avoid the Header() side-effect that phpqrcode emits
// when writing directly to stdout, which would corrupt PDF Content-Type headers.

function ac_qr_data_uri(string $url): string
{
    require_once __DIR__ . '/phpqrcode.php';

    // ── PNG via temp file (preferred – no header() side-effect) ──────────────
    $png_f = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qr_' . uniqid('', true) . '.png';
    try {
        QRcode::png($url, $png_f, QR_ECLEVEL_M, 4, 4);
        if (is_file($png_f) && filesize($png_f) > 0) {
            $data = file_get_contents($png_f);
            @unlink($png_f);
            return 'data:image/png;base64,' . base64_encode($data);
        }
    } catch (Throwable $e) {
        // fall through to SVG fallback
    }
    @unlink($png_f);

    // ── SVG fallback (no GD required) ────────────────────────────────────────
    $svg_f = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qr_' . uniqid('', true) . '.svg';
    try {
        QRcode::svg($url, $svg_f, QR_ECLEVEL_M, 4, 4);
        if (is_file($svg_f) && filesize($svg_f) > 0) {
            $data = file_get_contents($svg_f);
            @unlink($svg_f);
            return 'data:image/svg+xml;base64,' . base64_encode($data);
        }
    } catch (Throwable $e) {
        // ignore
    }
    @unlink($svg_f);

    return ''; // nothing worked – caller should handle empty URI gracefully
}

// ── Bangla (Bengali) font for the PDF ─────────────────────────────────────
//
// dompdf's bundled fonts have no Bengali glyphs, so Bangla text on a card
// (exam names, course titles, student names) renders as "???" in the PDF.
// Drop any Bengali-capable .ttf font into admin/admit-card/fonts/ (e.g.
// Noto Sans Bengali, SolaimanLipi, Kalpurush) and it is embedded
// automatically. A few well-known filenames are also looked up in
// assets/fonts as a fallback location.

function ac_bangla_font_file(): ?string
{
    static $checked = false, $path = null;
    if ($checked) return $path;
    $checked = true;

    foreach ((glob(__DIR__ . '/fonts/*.ttf') ?: []) as $f) {
        if (is_file($f)) return $path = $f;
    }

    $known  = ['NotoSansBengali-Regular.ttf', 'NotoSerifBengali-Regular.ttf',
               'SolaimanLipi.ttf', 'solaimanlipi.ttf', 'Kalpurush.ttf', 'kalpurush.ttf',
               'Nikosh.ttf', 'SiyamRupali.ttf', 'siyamrupali.ttf', 'bangla.ttf'];
    $assets = dirname(__DIR__, 2) . '/assets/fonts';
    foreach ($known as $n) {
        if (is_file($assets . '/' . $n)) return $path = $assets . '/' . $n;
    }
    return $path = null;
}

// ── Verification URL for a token ─────────────────────────────────────────────

function ac_verify_url(string $token): string
{
    return SITE_URL . '/admin/admit-card/verify.php?t=' . urlencode($token);
}

// ── Hall seat lookup (room + seat number from Hall Management) ───────────────

/**
 * Attach the student's exam room and seat (from Hall Management seat
 * assignments) to each course row. Every course gains 'hall_room' and
 * 'hall_seat' keys (empty string when no seat is assigned for that exam
 * date). Matching per date prefers the assignment whose course_code equals
 * the course's code, then one whose time_slot equals the course's time
 * slot, then the date's only assignment.
 */
function ac_attach_hall_seats(int $student_id, array $courses): array
{
    $dates = [];
    foreach ($courses as $c) {
        $d = (string)($c['exam_date'] ?? '');
        if ($d !== '') $dates[$d] = true;
    }

    $rows_by_date = [];
    if ($student_id > 0 && $dates) {
        try {
            $ph = implode(',', array_fill(0, count($dates), '?'));
            $st = db()->prepare(
                "SELECT a.exam_date, a.course_code, a.time_slot, a.col_no, a.seat_no, h.room_number
                   FROM hm_hall_assignments a
                   JOIN hm_halls h ON h.id = a.hall_id
                  WHERE a.student_id = ? AND a.exam_date IN ($ph)"
            );
            $st->execute(array_merge([$student_id], array_keys($dates)));
            foreach ($st->fetchAll() as $r) {
                $rows_by_date[(string)$r['exam_date']][] = $r;
            }
        } catch (Throwable $e) {
            // Hall Management tables may not exist yet — print without seats.
        }
    }

    foreach ($courses as &$c) {
        $c['hall_room'] = '';
        $c['hall_seat'] = '';
        $rows = $rows_by_date[(string)($c['exam_date'] ?? '')] ?? [];
        if (!$rows) continue;

        $match = null;
        $code  = strtoupper(trim((string)($c['course_code'] ?? '')));
        if ($code !== '') {
            foreach ($rows as $r) {
                if (strtoupper(trim((string)($r['course_code'] ?? ''))) === $code) { $match = $r; break; }
            }
        }
        if ($match === null) {
            $slot = trim((string)($c['time_slot'] ?? ''));
            if ($slot !== '') {
                foreach ($rows as $r) {
                    if (trim((string)($r['time_slot'] ?? '')) === $slot) { $match = $r; break; }
                }
            }
        }
        if ($match === null && count($rows) === 1) $match = $rows[0];

        if ($match !== null) {
            $c['hall_room'] = (string)$match['room_number'];
            $c['hall_seat'] = 'C' . (int)$match['col_no'] . '-S' . (int)$match['seat_no'];
        }
    }
    unset($c);

    return $courses;
}

// ── Build admit card HTML (used for both on-page preview and PDF) ─────────────

function ac_build_html(array $card, array $student, array $courses, string $qr_data_uri): string
{
    $logo_uri = acc_logo_data_uri();
    $dept_label = h($card['dept_faculty_label'] ?? $card['dept_name']);
    $program_label = h($card['program_name']);
    $exam_name  = h($card['exam_name']);
    $semester   = h($card['semester']);
    $batch_label = h($card['batch_label'] ?? ($card['batch_name_db'] ?? ''));
    $student_name = h($student['full_name']);
    $student_id   = h($student['student_id']);

    // Student photo — when the student has no photo, the photo field is
    // omitted from the PDF entirely (no empty placeholder box).
    $photo_html = '';
    if (!empty($student['photo'])) {
        $photo_abs = dirname(__DIR__) . '/uploads/students/photos/' . $student['photo'];
        if (is_file($photo_abs)) {
            $photo_mime = 'image/jpeg';
            $ext_p = strtolower(pathinfo($student['photo'], PATHINFO_EXTENSION));
            if ($ext_p === 'png')  $photo_mime = 'image/png';
            if ($ext_p === 'gif')  $photo_mime = 'image/gif';
            if ($ext_p === 'webp') $photo_mime = 'image/webp';
            $photo_b64  = base64_encode(file_get_contents($photo_abs));
            $photo_html = '<img src="data:' . $photo_mime . ';base64,' . $photo_b64 . '"
                                style="width:85px;height:105px;object-fit:cover;border:1px solid #ddd;"
                                alt="Student Photo">';
        }
    }

    // Course rows
    $course_rows = '';
    foreach ($courses as $c) {
        $date_str = $c['exam_date'] ? date('d/m/Y', strtotime($c['exam_date'])) : '—';
        $course_rows .= '<tr>'
            . '<td style="border:1px solid #000;padding:4px;">' . h($c['course_code'])  . '</td>'
            . '<td style="border:1px solid #000;padding:4px;text-align:left;">' . h($c['course_title']) . '</td>'
            . '<td style="border:1px solid #000;padding:4px;">' . h($date_str)          . '</td>'
            . '<td style="border:1px solid #000;padding:4px;">' . h($c['time_slot'] ?? '—')  . '</td>'
            . '<td style="border:1px solid #000;padding:4px;">' . h($c['section']   ?? '—')  . '</td>'
            . '<td style="border:1px solid #000;padding:4px;">' . h(($c['hall_room'] ?? '') !== '' ? $c['hall_room'] : '—') . '</td>'
            . '<td style="border:1px solid #000;padding:4px;">' . h(($c['hall_seat'] ?? '') !== '' ? $c['hall_seat'] : '—') . '</td>'
            . '</tr>';
    }
    if ($course_rows === '') {
        $course_rows = '<tr><td colspan="7" style="border:1px solid #000;padding:6px;text-align:center;color:#777;">No courses listed</td></tr>';
    }

    $logo_img = $logo_uri
        ? '<img src="' . $logo_uri . '" style="width:72px;height:auto;max-height:85px;" alt="Prime University">'
        : '<div style="width:72px;height:85px;border:1px solid #ccc;display:flex;align-items:center;
                       justify-content:center;font-size:11px;color:#777;">Logo</div>';

    // Bangla-capable font (when available): dompdf's core fonts render
    // Bengali text as "???", so an embedded font is declared and put first
    // in the family stack. The same file is registered for bold too —
    // otherwise bold cells (exam name, student name) would fall back to a
    // glyph-less face. Latin text keeps working: Bengali fonts ship Latin
    // glyphs as well.
    $bangla_font = ac_bangla_font_file();
    $font_face   = '';
    $font_stack  = 'Arial, Helvetica, sans-serif';
    if ($bangla_font !== null) {
        $src        = str_replace("'", '', $bangla_font);
        $font_face  = "@font-face { font-family: 'acbangla'; font-style: normal; font-weight: normal; src: url('" . $src . "') format('truetype'); }\n"
                    . "  @font-face { font-family: 'acbangla'; font-style: normal; font-weight: bold; src: url('" . $src . "') format('truetype'); }\n  ";
        $font_stack = "'acbangla', Arial, Helvetica, sans-serif";
    }

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">
<style>
  ' . $font_face . 'body { margin:0; padding:0; font-family:' . $font_stack . '; }
  @page { margin:10mm 12mm; }
</style>
</head><body>
<div style="max-width:750px;margin:0 auto;font-family:' . $font_stack . ';color:#000;background:#fff;">

  <!-- Header: logo + university/faculty/program (+ photo) on one line.
       Table layout is used because dompdf does not support flexbox. -->
  <table style="width:100%;border-collapse:collapse;margin-bottom:8px;">
    <tr>
      <td style="width:120px;text-align:center;vertical-align:middle;">' . $logo_img . '</td>
      <td style="text-align:center;vertical-align:middle;line-height:1.35;">
        <h1 style="margin:0;font-size:21px;font-weight:bold;">Prime University</h1>
        <div style="font-size:14px;font-weight:bold;">' . $dept_label . '</div>
        <div style="font-size:14px;font-weight:bold;">' . $program_label . '</div>
      </td>
      <td style="width:120px;text-align:center;vertical-align:middle;">' . $photo_html . '</td>
    </tr>
  </table>

  <!-- Admit Card title -->
  <div style="text-align:center;margin:10px 0 10px 0;">
    <span style="font-size:19px;font-weight:bold;border:3px solid #000;padding:2px 22px;display:inline-block;">Admit Card</span>
  </div>

  <!-- Student info + course table -->
  <table style="width:100%;border-collapse:collapse;text-align:center;font-size:12px;">
    <tbody>
      <tr>
        <td style="border:1px solid #000;padding:4px;width:12%;">Name</td>
        <td style="border:1px solid #000;padding:4px;font-weight:bold;width:30%;">' . $student_name . '</td>
        <td colspan="5" style="border:1px solid #000;padding:4px;font-size:12px;font-weight:bold;">' . $exam_name . '</td>
      </tr>
      <tr>
        <td style="border:1px solid #000;padding:4px;">ID No.</td>
        <td style="border:1px solid #000;padding:4px;font-weight:bold;">' . $student_id . '</td>
        <td colspan="3" style="border:1px solid #000;padding:4px;font-size:12px;font-weight:bold;">Batch: ' . $batch_label . '</td>
        <td colspan="2" style="border:1px solid #000;padding:4px;font-size:12px;font-weight:bold;">' . $semester . '</td>
      </tr>
      <tr style="font-weight:bold;font-size:12px;background:#f5f5f5;">
        <td style="border:1px solid #000;padding:5px;">Course Code</td>
        <td style="border:1px solid #000;padding:5px;">Course Title</td>
        <td style="border:1px solid #000;padding:5px;">Date</td>
        <td style="border:1px solid #000;padding:5px;">Time Slot</td>
        <td style="border:1px solid #000;padding:5px;">Section</td>
        <td style="border:1px solid #000;padding:5px;">Room</td>
        <td style="border:1px solid #000;padding:5px;">Seat</td>
      </tr>
      ' . $course_rows . '
    </tbody>
  </table>

  <!-- Seat guideline + department allocation notes -->
  <div style="margin-top:8px;font-size:10.5px;color:#333;line-height:1.5;">
    <div><strong>Seat guide:</strong> C = Column and S = Seat. For example, C3-S1 means Column 3, Seat 1 in the assigned room.</div>
    <div><strong>Note:</strong> The department may slightly change a student\'s seat or room as needed. Please follow the department\'s seat allocation on exam day.</div>
  </div>

  <!-- Footer with QR (table layout — dompdf does not support flexbox) -->
  <table style="width:100%;border-collapse:collapse;margin-top:8px;">
    <tr>
      <td style="font-size:11px;color:#555;line-height:1.5;vertical-align:bottom;">
        <p style="margin:6px 0 0 0;font-style:italic;color:#444;">
          This is a digitally generated admit card. You can authenticate it by scanning the QR code.
        </p>
      </td>
      <td style="width:95px;text-align:center;vertical-align:bottom;">
        <img src="' . $qr_data_uri . '" style="width:85px;height:85px;" alt="QR Code">
        <div style="font-size:9px;color:#666;margin-top:2px;">Scan to verify</div>
      </td>
    </tr>
  </table>

</div>
</body></html>';

    return $html;
}

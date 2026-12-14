import { ROLES } from '@/constants/roles';
import { ageFromDateOfBirth } from '@/utils/format';

export const SEX_FEMALE_ID = 2;
export const ENROLLMENT_NOT_ENROLLED_ID = 3;
export const SOURCE_OF_INCOME_SKIP_WORK_IDS = [3, 4, 5];
export const NON_SOLO_PARENT_STATUS_ID = 2;
export const SOLO_PARENT_STATUS_REGISTERED_ID = 1;

/**
 * Mirrors Resident::ageInMonths() — whole months since date of birth.
 */
export function ageInMonthsFromDateOfBirth(value, now = new Date()) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? '').trim());

    if (!match) {
        return null;
    }

    const birth = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));

    if (Number.isNaN(birth.getTime())) {
        return null;
    }

    let months = ((now.getFullYear() - birth.getFullYear()) * 12)
        + (now.getMonth() - birth.getMonth());

    if (now.getDate() < birth.getDate()) {
        months -= 1;
    }

    return months < 0 ? null : months;
}

export function residentAgeYears(resident) {
    if (resident?.age !== undefined && resident?.age !== null && resident?.age !== '') {
        return Number(resident.age);
    }

    return ageFromDateOfBirth(resident?.date_of_birth);
}

export function residentAgeMonths(resident) {
    if (resident?.age_in_months !== undefined && resident?.age_in_months !== null && resident?.age_in_months !== '') {
        return Number(resident.age_in_months);
    }

    return ageInMonthsFromDateOfBirth(resident?.date_of_birth);
}

export function isFemaleResident(resident) {
    if (Number(resident?.sex_id) === SEX_FEMALE_ID) {
        return true;
    }

    return String(resident?.sex ?? '').trim().toLowerCase() === 'female';
}

/**
 * Mirrors Resident::applicableSections() exactly.
 */
export function applicableSectionsFor(resident) {
    const age = residentAgeYears(resident);
    const months = residentAgeMonths(resident);

    return {
        education: age !== null && age >= 3,
        economic: age !== null && age >= 15,
        infant_health: months !== null && months >= 0 && months <= 11,
        health: true,
        women_health: isFemaleResident(resident) && age !== null && age >= 10 && age <= 54,
        sociocivic: age !== null && age >= 10,
        migration: true,
        ctc: age !== null && age >= 18,
        skills: age !== null && age >= 15,
    };
}

export function profilingResidentReady(resident) {
    return Boolean(resident?.resident_id)
        && (residentAgeYears(resident) !== null || residentAgeMonths(resident) !== null);
}

export function resolveApplicableSections(resident) {
    const local = applicableSectionsFor(resident);
    const fromApi = resident?.applicable_sections;

    if (residentAgeYears(resident) !== null || residentAgeMonths(resident) !== null) {
        return local;
    }

    if (fromApi && typeof fromApi === 'object') {
        return {
            ...local,
            ...fromApi,
        };
    }

    return local;
}

/**
 * Mirrors Resident::educationFieldRelevance().
 */
export function educationFieldRelevance(resident) {
    const age = residentAgeYears(resident);

    return {
        highest_level: age !== null && age >= 5,
        enrollment: age !== null && age >= 3 && age <= 24,
    };
}

/**
 * Mirrors Resident::sociocivicFieldRelevance().
 */
export function sociocivicFieldRelevance(resident) {
    const fromRecord = resident?.sociocivic?.field_relevance;

    if (fromRecord && typeof fromRecord === 'object') {
        return {
            solo_parent: Boolean(fromRecord.solo_parent),
            senior_citizen: Boolean(fromRecord.senior_citizen),
            barangay_voter: Boolean(fromRecord.barangay_voter),
        };
    }

    const age = residentAgeYears(resident);

    return {
        solo_parent: age !== null && age >= 10,
        senior_citizen: age !== null && age >= 60,
        barangay_voter: age !== null && age >= 15,
    };
}

export function sociocivicVoterFormState(record = {}) {
    const stored = String(record?.registered_barangay_voter ?? '').trim();

    if (stored && !/^(yes|no)$/i.test(stored)) {
        return {
            is_registered_barangay_voter: 'Yes',
            registered_barangay_voter: stored,
        };
    }

    if (/^yes$/i.test(stored) || record?.is_registered_barangay_voter === true) {
        return {
            is_registered_barangay_voter: 'Yes',
            registered_barangay_voter: '',
        };
    }

    if (/^no$/i.test(stored) || record?.is_registered_barangay_voter === false) {
        return {
            is_registered_barangay_voter: 'No',
            registered_barangay_voter: '',
        };
    }

    return {
        is_registered_barangay_voter: '',
        registered_barangay_voter: '',
    };
}

export function completenessRatio(resident) {
    const completeness = resident?.profiling_completeness;
    const applicable = Number(completeness?.applicable_count ?? 0);

    if (!completeness || applicable === 0) {
        return 1;
    }

    return Number(completeness.completed_count ?? 0) / applicable;
}

export function isProfileIncomplete(resident) {
    const completeness = resident?.profiling_completeness;

    if (!completeness) {
        return false;
    }

    return completeness.is_complete !== true;
}

export function canPerformCreate(auth, permission) {
    return auth.hasPermission(permission);
}

export function canPerformUpdate(auth, permissions) {
    if (auth.hasRole(ROLES.ADMIN)) {
        return true;
    }

    const list = Array.isArray(permissions) ? permissions : [permissions];

    return list.some((permission) => auth.hasPermission(permission));
}

export function isEnrollmentStatusEnrolled(option) {
    if (!option) {
        return false;
    }

    if (Number(option.id) === ENROLLMENT_NOT_ENROLLED_ID) {
        return false;
    }

    return String(option.label ?? '').trim().toLowerCase() !== 'no';
}

export function isFamilyPlanningNone(option) {
    if (!option) {
        return true;
    }

    return /\bnone\b/i.test(String(option.label ?? ''));
}

export function isNotApplicableLookup(option) {
    const text = String(option?.label ?? option ?? '').trim().toLowerCase();

    return /^(none|n\/a|n\.a\.?|na|not applicable)$/.test(text);
}

export function isNotApplicableSchoolLvl(option) {
    return isNotApplicableLookup(option);
}

/**
 * Maps Highest Level of Education labels to the matching School Level option.
 * Uses the live dropdown labels, not hardcoded IDs.
 */
const HIGHEST_TO_SCHOOL_PATTERNS = [
    { highest: /post[- ]?grad/i, school: /college|universit|post[- ]?grad/i },
    { highest: /college/i, school: /college|universit/i },
    { highest: /vocational|tech|tesda/i, school: /vocational|tech|tesda/i },
    { highest: /senior/i, school: /senior/i },
    { highest: /junior/i, school: /junior/i },
    { highest: /high school/i, school: /junior|high school/i },
    { highest: /elementary/i, school: /elementary/i },
    { highest: /pre[- ]?school|preschool/i, school: /pre[- ]?school|preschool|kindergarten/i },
    { highest: /no education|no grade|none|not applicable/i, school: /pre[- ]?school|preschool|kindergarten|day care/i },
];

export function schoolLvlIdForHighestEducation(highestOption, schoolLevels = []) {
    const highestLabel = String(highestOption?.label ?? highestOption ?? '').trim();

    if (!highestLabel) {
        return '';
    }

    const rule = HIGHEST_TO_SCHOOL_PATTERNS.find((item) => item.highest.test(highestLabel));

    if (!rule) {
        return '';
    }

    const usable = (schoolLevels ?? []).filter((option) => !isNotApplicableSchoolLvl(option));
    const match = usable.find((option) => rule.school.test(String(option.label ?? option ?? '')));

    return match?.id ?? match ?? '';
}

export function schoolLevelLabelForHighestEducation(highestLabel, schoolLevels = []) {
    return schoolLvlIdForHighestEducation(highestLabel, schoolLevels);
}

export function isNotApplicableHighestEduc(option) {
    const text = String(option?.label ?? option ?? '').trim().toLowerCase();

    return /^(no education|none|n\/a|n\.a\.?|na|not applicable)$/.test(text);
}

export function notApplicableHighestEducId(options) {
    const match = (options ?? []).find((option) => isNotApplicableHighestEduc(option));

    return match?.id ?? null;
}

export function notApplicableSchoolLvlId(options) {
    return notApplicableLookupId(options);
}

export function notApplicableLookupId(options) {
    const match = (options ?? []).find((option) => isNotApplicableLookup(option));

    return match?.id ?? null;
}

export function isRegisteredSoloParent(statusId, options = []) {
    const option = lookupById(options, statusId);
    const label = String(option?.label ?? '');

    if (/unregistered/i.test(label) || /non[- ]solo/i.test(label)) {
        return false;
    }

    if (option) {
        return /registered/i.test(label);
    }

    return Number(statusId) === SOLO_PARENT_STATUS_REGISTERED_ID;
}

/**
 * True when disability is a real condition (not empty / "None").
 * Mirrors Health::indicatesDisability().
 */
export function hasDisability(value) {
    const text = String(value ?? '').trim().toLowerCase();

    if (text === '') {
        return false;
    }

    return !/^(none|n\/a|n\.a\.?|na|not applicable)$/.test(text);
}

export function isActiveWorkStatus(option) {
    if (!option) {
        return false;
    }

    return !/\b(unemployed|none|not working|inactive|no work)\b/i.test(String(option.label ?? ''));
}

export function sourceOfIncomeSkipsWorkDetails(sourceOfIncomeId, options = []) {
    const id = Number(sourceOfIncomeId);

    if (SOURCE_OF_INCOME_SKIP_WORK_IDS.includes(id)) {
        return true;
    }

    const option = lookupById(options, sourceOfIncomeId);
    const label = String(option?.label ?? '').trim().toLowerCase();

    return /^(remittance|investments?|others?)$/.test(label);
}

export function lookupById(options, id) {
    // A form that shows one section (e.g. Migration on the certificate page)
    // passes only that section's lookups, so other lists may be missing.
    return (options ?? []).find((option) => Number(option.id) === Number(id)) ?? null;
}

export function firstLookupId(options) {
    return options?.[0]?.id ?? null;
}

export function titleCaseWords(value) {
    return String(value ?? '')
        .trim()
        .replace(/\w\S*/g, (word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase());
}

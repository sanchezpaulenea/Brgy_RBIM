import * as residentService from '@/services/residentService';
import { todayDate } from '@/utils/format';
import { classifyMigrationForm, transferMonthFromDate } from '@/utils/migration';
import { toId } from '@/utils/residentForm';
import {
    ENROLLMENT_NOT_ENROLLED_ID,
    educationFieldRelevance,
    hasDisability,
    isEnrollmentStatusEnrolled,
    isFamilyPlanningNone,
    isNotApplicableLookup,
    isNotApplicableSchoolLvl,
    isRegisteredSoloParent,
    lookupById,
    notApplicableHighestEducId,
    notApplicableLookupId,
    notApplicableSchoolLvlId,
    resolveApplicableSections,
    schoolLvlIdForHighestEducation,
    sociocivicFieldRelevance,
    sourceOfIncomeSkipsWorkDetails,
    titleCaseWords,
} from '@/utils/residentProfiling';
import {
    formatDecimalAmount,
    formatSoloParentId,
    monthlyIncomeValidationError,
    ncscRrnValidationError,
    placeNameValidationError,
    pwdIdValidationError,
    soloParentIdValidationError,
} from '@/utils/validation';

export const PROFILING_SECTION_ORDER = [
    'education',
    'economic',
    'infant_health',
    'health',
    'women_health',
    'sociocivic',
    'migration',
    'ctc',
    'skills',
];

export const PROFILING_SECTION_LABELS = {
    education: 'Education',
    economic: 'Economic',
    infant_health: 'Infant health',
    health: 'Health',
    women_health: "Women's health",
    sociocivic: 'Sociocivic',
    migration: 'Migration',
    ctc: 'Community tax certificate',
    skills: 'Skills',
};

export function emptySectionForm(key) {
    const forms = {
        education: {
            highest_lvl_of_educ_id: '',
            current_enrollement_status_id: '',
            school_lvl_id: '',
            place_of_school_brgy_id: '',
            place_of_school_label: '',
            school_id: '',
            school_label: '',
        },
        economic: {
            monthly_income: '',
            source_of_income_id: '',
            status_of_work_business_id: '',
            place_of_work_business: '',
        },
        infant_health: {
            place_of_delivery_id: '',
            place_of_delivery_name: '',
            birth_attendant_id: '',
            birth_attendant_name: '',
            immunization_id: '',
            immunization_name: '',
        },
        health: {
            health_insurance_id: '',
            health_insurance_name: '',
            facility_visited_past_12mos_id: '',
            facility_visited_name: '',
            facility_visit_reason_id: '',
            facility_visit_reason_name: '',
            disability_id: '',
            disability_name: '',
            pwd_id_number: '',
        },
        women_health: {
            number_pregnancies: '',
            living_children: '',
            family_planning_method_id: '',
            source_of_fp_method_id: '',
            have_intention_to_use_fp: '',
        },
        sociocivic: {
            solo_parent_status_id: '',
            solo_parent_id_number: '',
            registered_sen_citizen: '',
            ncsc_rrn_id_number: '',
            osca_id_number: '',
            is_registered_barangay_voter: '',
            registered_barangay_voter_id: '',
            registered_barangay_voter: '',
        },
        migration: {
            since_birth: false,
            date_of_transfer_in_brgy: '',
            reason_for_leaving_id: '',
            will_return_to_previous_residence: '',
            reason_for_transfer_id: '',
            duration_of_stay: '',
        },
        ctc: {
            has_valid_ctc: '',
            ctc_issued_here: '',
        },
        skills: {
            skills_development_training: '',
            skill_type_id: '',
            skill_type_name: '',
        },
    };

    return { ...(forms[key] ?? {}) };
}

export function profilingStepsFor(resident, { healthSaved = false } = {}) {
    const applicable = resolveApplicableSections(resident);

    return PROFILING_SECTION_ORDER.filter((key) => {
        if (applicable[key] !== true) {
            return false;
        }

        if (key === 'women_health' && !healthSaved) {
            return false;
        }

        return true;
    });
}

export function sectionRecordId(key, record) {
    if (!record) {
        return null;
    }

    const ids = {
        education: record.education_id,
        economic: record.economic_id,
        infant_health: record.infant_health_id,
        health: record.health_id,
        women_health: record.women_health_id,
        sociocivic: record.sociocivic_id,
        migration: record.migration_id,
        ctc: record.community_tax_cert,
        skills: record.skills_development_id,
    };

    return toId(ids[key]);
}

function requireCombobox(form, errors, idField, nameField, message) {
    if (toId(form[idField]) || String(form[nameField] ?? '').trim()) {
        delete errors[idField];
        return;
    }

    errors[idField] = message;
}

function requiredSelect(form, errors, field, message) {
    if (!toId(form[field])) {
        errors[field] = message;
    } else {
        delete errors[field];
    }
}

function requiredBoolean(form, errors, field, message) {
    if (form[field] !== true && form[field] !== false) {
        errors[field] = message;
    } else {
        delete errors[field];
    }
}

function requiredInteger(form, errors, field, message, { min = 0 } = {}) {
    const raw = String(form[field] ?? '').trim();

    if (raw === '') {
        errors[field] = message;

        return;
    }

    if (!/^\d+$/.test(raw)) {
        errors[field] = message.replace('is required.', 'must be a whole number.');

        return;
    }

    if (Number(raw) < min) {
        errors[field] = message.replace('is required.', `must be at least ${min}.`);

        return;
    }

    delete errors[field];
}

function requiredText(form, errors, field, message, { max = 45 } = {}) {
    const text = String(form[field] ?? '').trim();

    if (!text) {
        errors[field] = message;

        return;
    }

    if (text.length > max) {
        errors[field] = message.replace('is required.', `may not be longer than ${max} characters.`);

        return;
    }

    delete errors[field];
}

function optionalPlace(form, errors, field, label) {
    const message = placeNameValidationError(form[field], label, false);

    if (message) {
        errors[field] = message;
    } else {
        delete errors[field];
    }
}

function requiredPlace(form, errors, field, label) {
    const message = placeNameValidationError(form[field], label, true);

    if (message) {
        errors[field] = message;
    } else {
        delete errors[field];
    }
}

function nonSoloParentId(lookups) {
    const match = (lookups.soloParentStatus ?? []).find((option) => (
        /non[- ]solo/i.test(String(option.label ?? ''))
    ));

    return match?.id ?? 2;
}

export function validateSectionForm(key, form, errors, { lookups = {}, resident = {} } = {}) {
    Object.keys(errors).forEach((field) => {
        delete errors[field];
    });

    if (key === 'education') {
        const relevance = educationFieldRelevance(resident);

        if (relevance.highest_level) {
            requiredSelect(form, errors, 'highest_lvl_of_educ_id', 'Highest level of education is required.');
        }

        if (relevance.enrollment) {
            requiredSelect(form, errors, 'current_enrollement_status_id', 'Current enrollment status is required.');

            const enrolled = isEnrollmentStatusEnrolled(
                lookupById(lookups.currentEnrollmentStatus, form.current_enrollement_status_id),
            );

            if (enrolled) {
                requiredSelect(form, errors, 'school_lvl_id', 'School level is required.');
                requiredSelect(form, errors, 'place_of_school_brgy_id', 'School barangay is required.');

                if (isNotApplicableSchoolLvl(lookupById(lookups.schoolLvl, form.school_lvl_id))) {
                    errors.school_lvl_id = 'School level is required.';
                }

                const expectedSchoolLvlId = schoolLvlIdForHighestEducation(
                    lookupById(lookups.highestLvlOfEduc, form.highest_lvl_of_educ_id),
                    lookups.schoolLvl,
                );

                if (expectedSchoolLvlId && Number(form.school_lvl_id) !== Number(expectedSchoolLvlId)) {
                    errors.school_lvl_id = 'School level must match the highest level of education.';
                }
            }
        }
    }

    if (key === 'economic') {
        const incomeError = monthlyIncomeValidationError(form.monthly_income);

        if (incomeError) {
            errors.monthly_income = incomeError;
        } else {
            delete errors.monthly_income;
        }

        requiredSelect(form, errors, 'source_of_income_id', 'Source of income is required.');

        if (!sourceOfIncomeSkipsWorkDetails(form.source_of_income_id, lookups.sourceOfIncome)) {
            requiredSelect(form, errors, 'status_of_work_business_id', 'Status of work / business is required.');
            requiredPlace(form, errors, 'place_of_work_business', 'Place of work / business');
        }
    }

    if (key === 'infant_health') {
        requireCombobox(form, errors, 'place_of_delivery_id', 'place_of_delivery_name', 'Place of delivery is required.');
        requireCombobox(form, errors, 'birth_attendant_id', 'birth_attendant_name', 'Birth attendant is required.');
        requireCombobox(form, errors, 'immunization_id', 'immunization_name', 'Immunization is required.');
    }

    if (key === 'health') {
        requireCombobox(form, errors, 'health_insurance_id', 'health_insurance_name', 'Health insurance is required.');
        requireCombobox(form, errors, 'facility_visited_past_12mos_id', 'facility_visited_name', 'Facility visited past 12 months is required.');

        const facilityOption = lookupById(lookups.facilityVisited ?? [], form.facility_visited_past_12mos_id);
        const facilityHasValue = Boolean(toId(form.facility_visited_past_12mos_id) || String(form.facility_visited_name ?? '').trim());
        const facilityIsNone = isNotApplicableLookup(facilityOption)
            || isNotApplicableLookup(form.facility_visited_name);

        if (facilityHasValue && !facilityIsNone) {
            requireCombobox(form, errors, 'facility_visit_reason_id', 'facility_visit_reason_name', 'Facility visit reason is required.');
        } else {
            delete errors.facility_visit_reason_id;
            delete errors.facility_visit_reason;
        }

        const disabilityLabel = String(
            lookupById(lookups.disability ?? [], form.disability_id)?.label
                ?? form.disability_name
                ?? form.disability
                ?? '',
        ).trim();

        if (!form.disability_id && !disabilityLabel) {
            errors.disability_id = 'Disability is required.';
        } else {
            delete errors.disability_id;
        }

        if (disabilityLabel.length > 45) {
            errors.disability_id = 'Disability may not be longer than 45 characters.';
        }

        if (hasDisability(disabilityLabel)) {
            const pwdIdError = pwdIdValidationError(form.pwd_id_number);

            if (pwdIdError) {
                errors.pwd_id_number = pwdIdError;
            } else {
                delete errors.pwd_id_number;
            }
        } else {
            delete errors.pwd_id_number;
        }
    }

    if (key === 'women_health') {
        requiredInteger(form, errors, 'number_pregnancies', 'Number of pregnancies is required.');
        requiredInteger(form, errors, 'living_children', 'Living children is required.');
        requiredSelect(form, errors, 'family_planning_method_id', 'Family planning method is required.');

        const familyPlanningNone = isFamilyPlanningNone(
            lookupById(lookups.familyPlanningMethod, form.family_planning_method_id),
        );

        if (!familyPlanningNone) {
            requiredSelect(form, errors, 'source_of_fp_method_id', 'Source of family planning method is required.');
        } else {
            delete errors.source_of_fp_method_id;
        }

        if (form.family_planning_method_id && familyPlanningNone) {
            requiredBoolean(form, errors, 'have_intention_to_use_fp', 'Intention to use family planning is required.');
        } else {
            delete errors.have_intention_to_use_fp;
        }
    }

    if (key === 'sociocivic') {
        const relevance = sociocivicFieldRelevance(resident);

        if (relevance.solo_parent) {
            requiredSelect(form, errors, 'solo_parent_status_id', 'Solo parent status is required.');

            if (isRegisteredSoloParent(form.solo_parent_status_id, lookups.soloParentStatus ?? [])) {
                const soloParentIdError = soloParentIdValidationError(form.solo_parent_id_number);

                if (soloParentIdError) {
                    errors.solo_parent_id_number = soloParentIdError;
                } else {
                    delete errors.solo_parent_id_number;
                }
            } else {
                delete errors.solo_parent_id_number;
            }
        }

        if (relevance.senior_citizen) {
            requiredBoolean(form, errors, 'registered_sen_citizen', 'Registered senior citizen is required.');

            if (form.registered_sen_citizen === true) {
                const ncscError = ncscRrnValidationError(form.ncsc_rrn_id_number, true);

                if (ncscError) {
                    errors.ncsc_rrn_id_number = ncscError;
                } else {
                    delete errors.ncsc_rrn_id_number;
                }

                const osca = String(form.osca_id_number ?? '').trim();

                if (osca.length > 45) {
                    errors.osca_id_number = 'OSCA ID number may not be longer than 45 characters.';
                } else {
                    delete errors.osca_id_number;
                }
            }
        }

        if (relevance.barangay_voter) {
            if (!['Yes', 'No'].includes(String(form.is_registered_barangay_voter ?? '').trim())) {
                errors.is_registered_barangay_voter = 'Registered barangay voter is required.';
            } else {
                delete errors.is_registered_barangay_voter;
            }

            if (form.is_registered_barangay_voter === 'Yes') {
                requiredPlace(form, errors, 'registered_barangay_voter', 'Registered voter barangay');
            }
        }
    }

    if (key === 'migration') {
        const classification = classifyMigrationForm(form, { dateOfBirth: resident?.date_of_birth });

        if (form.since_birth === true) {
            if (!resident?.date_of_birth) {
                errors.date_of_transfer_in_brgy = 'Enter the date of birth in demographics before marking Since Birth.';
            } else if (String(resident.date_of_birth).slice(0, 10) > todayDate()) {
                errors.date_of_transfer_in_brgy = 'Date of birth cannot be in the future.';
            }
        } else if (!form.date_of_transfer_in_brgy) {
            errors.date_of_transfer_in_brgy = 'Date of transfer is required.';
        } else if (String(form.date_of_transfer_in_brgy) > todayDate()) {
            errors.date_of_transfer_in_brgy = 'Date of transfer cannot be in the future.';
        }

        if (classification.migrantOrTransient) {
            requiredSelect(form, errors, 'reason_for_leaving_id', 'Reason for leaving is required for migrants and transients.');
            requiredSelect(form, errors, 'reason_for_transfer_id', 'Reason for transfer is required for migrants and transients.');
            requiredBoolean(
                form,
                errors,
                'will_return_to_previous_residence',
                'Indicate whether the resident plans to return to the previous residence.',
            );

            if (form.will_return_to_previous_residence === true && !form.duration_of_stay) {
                errors.duration_of_stay = 'Indicate until when the resident intends to stay.';
            } else if (form.will_return_to_previous_residence === true && form.duration_of_stay) {
                const transfer = transferMonthFromDate(
                    form.since_birth === true ? resident?.date_of_birth : form.date_of_transfer_in_brgy,
                );
                const stay = transferMonthFromDate(form.duration_of_stay);

                if (transfer && stay && stay <= transfer) {
                    errors.duration_of_stay = 'Intend of stay date must be after the date of transfer.';
                }
            }
        }
    }

    if (key === 'ctc') {
        requiredBoolean(form, errors, 'has_valid_ctc', 'Has valid community tax certificate is required.');

        if (form.has_valid_ctc === true) {
            requiredBoolean(form, errors, 'ctc_issued_here', 'Community tax certificate issued here is required.');
        }
    }

    if (key === 'skills') {
        requiredText(form, errors, 'skills_development_training', 'Skills development training is required.');
        requireCombobox(form, errors, 'skill_type_id', 'skill_type_name', 'Skill type is required.');
    }

    return Object.keys(errors).length === 0;
}

function assignComboboxPayload(payload, form, idField, nameField, labelField) {
    if (toId(form[idField])) {
        payload[idField] = Number(form[idField]);
        delete payload[labelField];
        delete payload[nameField];
        return;
    }

    const typed = String(form[nameField] ?? form[labelField] ?? '').trim();

    if (typed) {
        payload[labelField] = typed;
        delete payload[idField];
    }

    delete payload[nameField];
}

function toPayloadValue(value) {
    if (value === '') {
        return null;
    }

    return value;
}

export function prepareSectionPayload(key, form, { lookups = {}, resident = {} } = {}) {
    const payload = {};

    Object.entries(form).forEach(([field, value]) => {
        payload[field] = toPayloadValue(value);
    });

    if (key === 'education') {
        const relevance = educationFieldRelevance(resident);

        if (!relevance.highest_level) {
            payload.highest_lvl_of_educ_id = notApplicableHighestEducId(lookups.highestLvlOfEduc);
        }

        if (!relevance.enrollment || !isEnrollmentStatusEnrolled(
            lookupById(lookups.currentEnrollmentStatus, form.current_enrollement_status_id),
        )) {
            payload.place_of_school_brgy_id = null;
            payload.school_id = null;
            delete payload.place_of_school_label;
            payload.school_lvl_id = notApplicableSchoolLvlId(lookups.schoolLvl);
        }

        if (!relevance.enrollment) {
            payload.current_enrollement_status_id = ENROLLMENT_NOT_ENROLLED_ID;
        }

        delete payload.place_of_school_label;
        delete payload.school_label;
    }

    if (key === 'economic') {
        if (sourceOfIncomeSkipsWorkDetails(form.source_of_income_id, lookups.sourceOfIncome)) {
            payload.status_of_work_business_id = notApplicableLookupId(lookups.statusOfWorkBusiness);
            payload.place_of_work_business = null;
        }
    }

    if (key === 'infant_health') {
        assignComboboxPayload(payload, form, 'place_of_delivery_id', 'place_of_delivery_name', 'place_of_delivery');
        assignComboboxPayload(payload, form, 'birth_attendant_id', 'birth_attendant_name', 'birth_attendant');
        assignComboboxPayload(payload, form, 'immunization_id', 'immunization_name', 'immunization');
    }

    if (key === 'health') {
        assignComboboxPayload(payload, form, 'health_insurance_id', 'health_insurance_name', 'health_insurance');
        assignComboboxPayload(payload, form, 'facility_visited_past_12mos_id', 'facility_visited_name', 'facility_visited_past_12mos');

        const facilityOption = lookupById(lookups.facilityVisited ?? [], form.facility_visited_past_12mos_id);

        if (isNotApplicableLookup(facilityOption)) {
            payload.facility_visit_reason_id = notApplicableLookupId(lookups.facilityVisitReason);
            delete payload.facility_visit_reason;
        } else {
            assignComboboxPayload(payload, form, 'facility_visit_reason_id', 'facility_visit_reason_name', 'facility_visit_reason');
        }

        // pwd_id_number is a 16-digit reference, not a quantity: keep leading zeros.
        const disabilityLabel = String(
            lookupById(lookups.disability ?? [], form.disability_id)?.label
                ?? form.disability_name
                ?? form.disability
                ?? '',
        ).trim();
        payload.pwd_id_number = hasDisability(disabilityLabel)
            ? String(form.pwd_id_number ?? '').replace(/\D/g, '') || null
            : null;

        if (form.disability_id) {
            payload.disability_id = Number(form.disability_id);
            delete payload.disability;
        } else if (disabilityLabel) {
            payload.disability = disabilityLabel;
            delete payload.disability_id;
        }

        delete payload.disability_name;
        delete payload.health_insurance_name;
        delete payload.facility_visited_name;
        delete payload.facility_visit_reason_name;
    }

    if (key === 'women_health') {
        payload.family_planning_method_id = Number(form.family_planning_method_id);

        if (isFamilyPlanningNone(lookupById(lookups.familyPlanningMethod, form.family_planning_method_id))) {
            payload.source_of_fp_method_id = notApplicableLookupId(lookups.sourceOfFpMethod);
            payload.have_intention_to_use_fp = form.have_intention_to_use_fp === true;
        } else {
            payload.source_of_fp_method_id = form.source_of_fp_method_id ? Number(form.source_of_fp_method_id) : null;
            payload.have_intention_to_use_fp = true;
        }
    }

    if (key === 'sociocivic') {
        const relevance = sociocivicFieldRelevance(resident);

        if (!relevance.solo_parent) {
            payload.solo_parent_status_id = nonSoloParentId(lookups);
        }

        payload.solo_parent_id_number = relevance.solo_parent
            && isRegisteredSoloParent(payload.solo_parent_status_id, lookups.soloParentStatus ?? [])
            ? formatSoloParentId(form.solo_parent_id_number) || null
            : null;

        if (!relevance.senior_citizen) {
            payload.registered_sen_citizen = false;
            payload.ncsc_rrn_id_number = null;
            payload.osca_id_number = null;
        } else if (form.registered_sen_citizen !== true) {
            payload.registered_sen_citizen = false;
            payload.ncsc_rrn_id_number = null;
            payload.osca_id_number = null;
        }

        if (!relevance.barangay_voter || form.is_registered_barangay_voter !== 'Yes') {
            payload.registered_barangay_voter = null;
        }

        delete payload.is_registered_barangay_voter;
        delete payload.registered_barangay_voter_id;
    }

    if (key === 'ctc') {
        payload.has_valid_ctc = form.has_valid_ctc === true;
        payload.ctc_issued_here = form.has_valid_ctc === true
            ? form.ctc_issued_here === true
            : false;
    }

    if (key === 'migration') {
        const classification = classifyMigrationForm(form, { dateOfBirth: resident?.date_of_birth });
        payload.since_birth = form.since_birth === true;

        if (classification.nonMigrant) {
            payload.date_of_transfer_in_brgy = resident?.date_of_birth || classification.transferDate || null;
            payload.reason_for_leaving_id = notApplicableLookupId(lookups.reasonForLeaving);
            payload.will_return_to_previous_residence = false;
            payload.reason_for_transfer_id = notApplicableLookupId(lookups.reasonForTransfer);
            payload.duration_of_stay = null;
        } else if (form.will_return_to_previous_residence !== true) {
            payload.duration_of_stay = null;
        }
    }

    if (key === 'skills') {
        if (payload.skills_development_training) {
            payload.skills_development_training = titleCaseWords(payload.skills_development_training);
        }

        assignComboboxPayload(payload, form, 'skill_type_id', 'skill_type_name', 'skill_type');
    }

    if (key === 'economic' && payload.monthly_income !== null) {
        // decimal(10,2) column: send a plain decimal string so trailing
        // zeros and cents survive the round trip.
        payload.monthly_income = formatDecimalAmount(payload.monthly_income);
    }

    if (key === 'women_health') {
        if (payload.number_pregnancies !== null) {
            payload.number_pregnancies = Number(payload.number_pregnancies);
        }

        if (payload.living_children !== null) {
            payload.living_children = Number(payload.living_children);
        }
    }

    return payload;
}

export async function persistSectionRecord(key, residentId, payload, existingRecord = null) {
    const recordId = sectionRecordId(key, existingRecord);

    if (key === 'education') {
        return recordId
            ? residentService.updateEducation(recordId, payload)
            : residentService.createEducation(residentId, payload);
    }

    if (key === 'economic') {
        return recordId
            ? residentService.updateEconomic(recordId, payload)
            : residentService.createEconomic(residentId, payload);
    }

    if (key === 'infant_health') {
        return recordId
            ? residentService.updateInfantHealth(recordId, payload)
            : residentService.createInfantHealth(residentId, payload);
    }

    if (key === 'health') {
        return recordId
            ? residentService.updateHealth(recordId, payload)
            : residentService.createHealth(residentId, payload);
    }

    if (key === 'women_health') {
        return recordId
            ? residentService.updateWomenHealth(recordId, payload)
            : residentService.createWomenHealth(residentId, payload);
    }

    if (key === 'sociocivic') {
        return recordId
            ? residentService.updateSociocivic(recordId, payload)
            : residentService.createSociocivic(residentId, payload);
    }

    if (key === 'migration') {
        return recordId
            ? residentService.updateMigration(recordId, payload)
            : residentService.createMigration(residentId, payload);
    }

    if (key === 'ctc') {
        return recordId
            ? residentService.updateCtc(recordId, payload)
            : residentService.createCtc(residentId, payload);
    }

    if (key === 'skills') {
        return recordId
            ? residentService.updateSkills(recordId, payload)
            : residentService.createSkills(residentId, payload);
    }

    throw new Error(`Unknown profiling section: ${key}`);
}

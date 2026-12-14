<template>
    <div class="grid gap-4 sm:grid-cols-2">
        <template v-if="section === 'education'">
            <div v-if="educationRelevance.highest_level">
                <label class="rbim-label" :for="`${idPrefix}-highest_lvl_of_educ_id`">
                    Highest Level of Education<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-highest_lvl_of_educ_id`"
                    v-model="form.highest_lvl_of_educ_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.highest_lvl_of_educ_id }"
                    @change="errors.highest_lvl_of_educ_id = ''"
                >
                    <option value="">Select education level</option>
                    <option v-for="option in lookups.highestLvlOfEduc" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.highest_lvl_of_educ_id" class="rbim-error">{{ errors.highest_lvl_of_educ_id }}</p>
            </div>
            <div v-if="educationRelevance.enrollment">
                <label class="rbim-label" :for="`${idPrefix}-current_enrollement_status_id`">
                    Current Enrollment Status<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-current_enrollement_status_id`"
                    v-model="form.current_enrollement_status_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.current_enrollement_status_id }"
                    @change="errors.current_enrollement_status_id = ''"
                >
                    <option value="">Select enrollment status</option>
                    <option v-for="option in lookups.currentEnrollmentStatus" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.current_enrollement_status_id" class="rbim-error">{{ errors.current_enrollement_status_id }}</p>
            </div>
            <template v-if="educationRelevance.enrollment && educationEnrolled">
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-school_lvl_id`">
                        School Level<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="`${idPrefix}-school_lvl_id`"
                        v-model="form.school_lvl_id"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.school_lvl_id, 'bg-slate-50': educationEnrolled }"
                        :disabled="educationEnrolled"
                    >
                        <option value="">Select school level</option>
                        <option v-for="option in enrolledSchoolLevels" :key="option.id" :value="option.id">{{ option.label }}</option>
                    </select>
                    <p v-if="errors.school_lvl_id" class="rbim-error">{{ errors.school_lvl_id }}</p>
                    <p v-else class="rbim-hint">Automatically selected from Highest Level of Education.</p>
                </div>
                <div class="sm:col-span-2">
                    <LookupCombobox
                        :model-value="form.place_of_school_brgy_id"
                        :options="schoolBarangayOptions"
                        :search="searchSchoolBarangays"
                        label="School Barangay"
                        placeholder="Search barangay"
                        :input-id="`${idPrefix}-place_of_school_brgy_id`"
                        :error="errors.place_of_school_brgy_id"
                        hint="Search the barangay where the school is located. The list includes the city or municipality so similarly named barangays stay distinct."
                        required
                        @update:model-value="selectSchoolBarangay"
                        @update:query="rememberSchoolBarangayLabel"
                    />
                </div>
                <div class="sm:col-span-2">
                    <LookupCombobox
                        :model-value="form.school_id"
                        :options="schoolOptions"
                        :search="searchSchools"
                        can-create
                        :max-length="150"
                        label="School/University Name"
                        placeholder="Search school or university"
                        :input-id="`${idPrefix}-school_id`"
                        :display-value="form.school_label || ''"
                        :error="errors.school_id || schoolError"
                        hint="Type at least 2 letters to search. If the school is not listed, choose Add to save it."
                        @update:model-value="selectSchool"
                        @update:query="rememberSchoolLabel"
                        @create="addSchool"
                    />
                </div>
            </template>
            <p
                v-if="!educationRelevance.highest_level && !educationRelevance.enrollment"
                class="sm:col-span-2 text-sm text-slate-500"
            >
                No education fields apply at this resident's current age.
            </p>
        </template>

        <template v-else-if="section === 'economic'">
            <div>
                <label class="rbim-label" :for="`${idPrefix}-monthly_income`">
                    Monthly Income<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-monthly_income`"
                    v-model="form.monthly_income"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    placeholder="0.00"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.monthly_income }"
                    @blur="form.monthly_income = formatDecimalAmount(form.monthly_income)"
                    @input="errors.monthly_income = ''"
                >
                <p v-if="errors.monthly_income" class="rbim-error">{{ errors.monthly_income }}</p>
                <p v-else class="rbim-hint">Amount in pesos, up to two decimal places (e.g. 12500.00).</p>
            </div>
            <div>
                <label class="rbim-label" :for="`${idPrefix}-source_of_income_id`">
                    Source of Income<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-source_of_income_id`"
                    v-model="form.source_of_income_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.source_of_income_id }"
                    @change="errors.source_of_income_id = ''"
                >
                    <option value="">Select source of income</option>
                    <option v-for="option in lookups.sourceOfIncome" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.source_of_income_id" class="rbim-error">{{ errors.source_of_income_id }}</p>
            </div>
            <p v-if="economicSkipsWorkDetails" class="sm:col-span-2 text-sm text-slate-500">
                Status of work/business and place of work/business do not apply to this source of income and are skipped.
            </p>
            <div v-if="economicShowsWorkDetails">
                <label class="rbim-label" :for="`${idPrefix}-status_of_work_business_id`">
                    Status of Work/Business<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-status_of_work_business_id`"
                    v-model="form.status_of_work_business_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.status_of_work_business_id }"
                    @change="errors.status_of_work_business_id = ''"
                >
                    <option value="">Select work/business status</option>
                    <option v-for="option in lookups.statusOfWorkBusiness" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.status_of_work_business_id" class="rbim-error">{{ errors.status_of_work_business_id }}</p>
            </div>
            <div v-if="economicShowsWorkDetails">
                <label class="rbim-label" :for="`${idPrefix}-place_of_work_business`">
                    Place of Work/Business<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-place_of_work_business`"
                    v-model="form.place_of_work_business"
                    type="text"
                    maxlength="60"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.place_of_work_business }"
                    @input="errors.place_of_work_business = ''"
                >
                <p v-if="errors.place_of_work_business" class="rbim-error">{{ errors.place_of_work_business }}</p>
            </div>
        </template>

        <template v-else-if="section === 'infant_health'">
            <LookupCombobox
                v-model="form.place_of_delivery_id"
                v-model:query="form.place_of_delivery_name"
                :options="lookups.placeOfDelivery ?? []"
                :input-id="`${idPrefix}-place_of_delivery`"
                label="Place of Delivery"
                placeholder="Search or type a place of delivery"
                required
                can-create
                :limit="5"
                :error="errors.place_of_delivery_id || errors.place_of_delivery"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('placeOfDelivery', () => lookupService.createPlaceOfDelivery({ place_of_delivery: name }), 'place_of_delivery_id', 'place_of_delivery_name', 'place_of_delivery_id')"
            />
            <LookupCombobox
                v-model="form.birth_attendant_id"
                v-model:query="form.birth_attendant_name"
                :options="lookups.birthAttendant ?? []"
                :input-id="`${idPrefix}-birth_attendant`"
                label="Birth Attendant"
                placeholder="Search or type a birth attendant"
                required
                can-create
                :limit="5"
                :error="errors.birth_attendant_id || errors.birth_attendant"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('birthAttendant', () => lookupService.createBirthAttendant({ birth_attendant: name }), 'birth_attendant_id', 'birth_attendant_name', 'birth_attendant_id')"
            />
            <LookupCombobox
                v-model="form.immunization_id"
                v-model:query="form.immunization_name"
                :options="lookups.immunization ?? []"
                :input-id="`${idPrefix}-immunization`"
                label="Immunization"
                placeholder="Search or type a vaccine"
                required
                can-create
                :limit="5"
                :error="errors.immunization_id || errors.immunization"
                hint="Write the vaccine last received by the infant."
                @create="(name) => createLookup('immunization', () => lookupService.createImmunization({ immunization: name }), 'immunization_id', 'immunization_name', 'immunization_id')"
            />
        </template>

        <template v-else-if="section === 'health'">
            <LookupCombobox
                v-model="form.health_insurance_id"
                v-model:query="form.health_insurance_name"
                :options="lookups.healthInsurance ?? []"
                :input-id="`${idPrefix}-health_insurance`"
                label="Health Insurance"
                placeholder="Search or type a health insurance"
                required
                can-create
                :limit="5"
                :error="errors.health_insurance_id || errors.health_insurance"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('healthInsurance', () => lookupService.createHealthInsurance({ health_insurance: name }), 'health_insurance_id', 'health_insurance_name', 'health_insurance_id')"
            />
            <LookupCombobox
                v-model="form.facility_visited_past_12mos_id"
                v-model:query="form.facility_visited_name"
                :options="lookups.facilityVisited ?? []"
                :input-id="`${idPrefix}-facility_visited`"
                label="Facility Visited Past 12 Months"
                placeholder="Search or type a facility"
                required
                can-create
                :limit="5"
                :error="errors.facility_visited_past_12mos_id || errors.facility_visited_past_12mos"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('facilityVisited', () => lookupService.createFacilityVisited({ facility_visited_past_12mos: name }), 'facility_visited_past_12mos_id', 'facility_visited_name', 'facility_visited_past_12mos_id')"
            />
            <LookupCombobox
                v-if="showsFacilityVisitReason"
                v-model="form.facility_visit_reason_id"
                v-model:query="form.facility_visit_reason_name"
                :options="lookups.facilityVisitReason ?? []"
                :input-id="`${idPrefix}-facility_visit_reason`"
                label="Facility Visit Reason"
                placeholder="Search or type a visit reason"
                required
                can-create
                :limit="5"
                :error="errors.facility_visit_reason_id || errors.facility_visit_reason"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('facilityVisitReason', () => lookupService.createFacilityVisitReason({ facility_visit_reason: name }), 'facility_visit_reason_id', 'facility_visit_reason_name', 'facility_visit_reason_id')"
            />
            <LookupCombobox
                v-model="form.disability_id"
                v-model:query="form.disability_name"
                :options="lookups.disability ?? []"
                :input-id="`${idPrefix}-disability`"
                label="Disability"
                placeholder="Search or type a disability"
                required
                can-create
                :limit="5"
                :error="errors.disability_id || errors.disability"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="createDisability"
            />
            <div v-if="showsPwdId">
                <label class="rbim-label" :for="`${idPrefix}-pwd_id_number`">
                    PWD ID Number
                </label>
                <input
                    :id="`${idPrefix}-pwd_id_number`"
                    v-model="form.pwd_id_number"
                    type="text"
                    inputmode="numeric"
                    autocomplete="off"
                    :maxlength="PWD_ID_DIGITS"
                    :placeholder="'0'.repeat(PWD_ID_DIGITS)"
                    class="rbim-input font-mono tracking-wider"
                    :class="{ 'rbim-input-error': errors.pwd_id_number }"
                    @input="form.pwd_id_number = digitsOnly($event.target.value).slice(0, PWD_ID_DIGITS); delete errors.pwd_id_number"
                >
                <p v-if="errors.pwd_id_number" class="rbim-error">{{ errors.pwd_id_number }}</p>
                <p v-else class="rbim-hint">{{ PWD_ID_DIGITS }} digits, numbers only. Leave blank if the resident has no PWD ID.</p>
            </div>
        </template>

        <template v-else-if="section === 'women_health'">
            <div>
                <label class="rbim-label" :for="`${idPrefix}-number_pregnancies`">
                    Number of Pregnancies<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-number_pregnancies`"
                    v-model="form.number_pregnancies"
                    type="number"
                    min="0"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.number_pregnancies }"
                    @change="errors.number_pregnancies = ''"
                >
                <p v-if="errors.number_pregnancies" class="rbim-error">{{ errors.number_pregnancies }}</p>
            </div>
            <div>
                <label class="rbim-label" :for="`${idPrefix}-living_children`">
                    Living Children<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-living_children`"
                    v-model="form.living_children"
                    type="number"
                    min="0"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.living_children }"
                    :readonly="hasNoPregnancies"
                >
                <p v-if="errors.living_children" class="rbim-error">{{ errors.living_children }}</p>
                <p v-else-if="hasNoPregnancies" class="rbim-hint">Set to 0 because the number of pregnancies is 0.</p>
            </div>
            <div>
                <label class="rbim-label" :for="`${idPrefix}-family_planning_method_id`">
                    Family Planning Method<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-family_planning_method_id`"
                    v-model="form.family_planning_method_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.family_planning_method_id }"
                    @change="errors.family_planning_method_id = ''"
                >
                    <option value="">Select family planning method</option>
                    <option v-for="option in lookups.familyPlanningMethod" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.family_planning_method_id" class="rbim-error">{{ errors.family_planning_method_id }}</p>
            </div>
            <template v-if="!familyPlanningIsNone">
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-source_of_fp_method_id`">
                        Source of Family Planning Method<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="`${idPrefix}-source_of_fp_method_id`"
                        v-model="form.source_of_fp_method_id"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.source_of_fp_method_id }"
                        @change="errors.source_of_fp_method_id = ''"
                    >
                        <option value="">Select source of method</option>
                        <option v-for="option in lookups.sourceOfFpMethod" :key="option.id" :value="option.id">{{ option.label }}</option>
                    </select>
                    <p v-if="errors.source_of_fp_method_id" class="rbim-error">{{ errors.source_of_fp_method_id }}</p>
                </div>
            </template>
            <div v-if="showsIntentionToUseFp">
                <label class="rbim-label" :for="`${idPrefix}-have_intention_to_use_fp`">
                    Intention to Use Family Planning<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-have_intention_to_use_fp`"
                    :value="booleanSelectValue(form.have_intention_to_use_fp)"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.have_intention_to_use_fp }"
                    @change="form.have_intention_to_use_fp = parseBoolean($event.target.value); delete errors.have_intention_to_use_fp"
                >
                    <option value="">Select intention</option>
                    <option value="true">Yes</option>
                    <option value="false">No</option>
                </select>
                <p v-if="errors.have_intention_to_use_fp" class="rbim-error">{{ errors.have_intention_to_use_fp }}</p>
            </div>
        </template>

        <template v-else-if="section === 'sociocivic'">
            <div v-if="sociocivicRelevance.solo_parent">
                <label class="rbim-label" :for="`${idPrefix}-solo_parent_status_id`">
                    Solo Parent Status<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-solo_parent_status_id`"
                    v-model="form.solo_parent_status_id"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.solo_parent_status_id }"
                    @change="errors.solo_parent_status_id = ''"
                >
                    <option value="">Select solo parent status</option>
                    <option v-for="option in lookups.soloParentStatus" :key="option.id" :value="option.id">{{ option.label }}</option>
                </select>
                <p v-if="errors.solo_parent_status_id" class="rbim-error">{{ errors.solo_parent_status_id }}</p>
            </div>
            <div v-if="sociocivicRelevance.solo_parent && soloParentIsRegistered">
                <label class="rbim-label" :for="`${idPrefix}-solo_parent_id_number`">
                    Solo Parent ID<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-solo_parent_id_number`"
                    v-model="form.solo_parent_id_number"
                    type="text"
                    maxlength="25"
                    autocomplete="off"
                    :placeholder="SOLO_PARENT_ID_PLACEHOLDER"
                    class="rbim-input font-mono"
                    :class="{ 'rbim-input-error': errors.solo_parent_id_number }"
                    @blur="form.solo_parent_id_number = formatSoloParentId(form.solo_parent_id_number)"
                    @input="errors.solo_parent_id_number = ''"
                >
                <p v-if="errors.solo_parent_id_number" class="rbim-error">{{ errors.solo_parent_id_number }}</p>
                <p v-else class="rbim-hint">10-digit PSGC code, year and month of issuance, then a 6-digit registry count.</p>
            </div>
            <div v-if="sociocivicRelevance.senior_citizen">
                <label class="rbim-label" :for="`${idPrefix}-registered_sen_citizen`">
                    Registered Senior Citizen<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-registered_sen_citizen`"
                    :value="booleanSelectValue(form.registered_sen_citizen)"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.registered_sen_citizen }"
                    @change="form.registered_sen_citizen = parseBoolean($event.target.value); delete errors.registered_sen_citizen"
                >
                    <option value="">Select senior citizen status</option>
                    <option value="true">Yes</option>
                    <option value="false">No</option>
                </select>
                <p v-if="errors.registered_sen_citizen" class="rbim-error">{{ errors.registered_sen_citizen }}</p>
            </div>
            <template v-if="sociocivicRelevance.senior_citizen && form.registered_sen_citizen === true">
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-ncsc_rrn_id_number`">
                        NCSC-RRN<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <input
                        :id="`${idPrefix}-ncsc_rrn_id_number`"
                        v-model="form.ncsc_rrn_id_number"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        :maxlength="NCSC_RRN_MAX_DIGITS"
                        :placeholder="`${NCSC_RRN_MIN_DIGITS}-${NCSC_RRN_MAX_DIGITS} digit RRN`"
                        class="rbim-input font-mono"
                        :class="{ 'rbim-input-error': errors.ncsc_rrn_id_number }"
                        @input="form.ncsc_rrn_id_number = digitsOnly($event.target.value).slice(0, NCSC_RRN_MAX_DIGITS); delete errors.ncsc_rrn_id_number"
                    >
                    <p v-if="errors.ncsc_rrn_id_number" class="rbim-error">{{ errors.ncsc_rrn_id_number }}</p>
                    <p v-else class="rbim-hint">{{ NCSC_RRN_MIN_DIGITS }} to {{ NCSC_RRN_MAX_DIGITS }} digits, numbers only.</p>
                </div>
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-osca_id_number`">
                        OSCA ID Number
                    </label>
                    <input
                        :id="`${idPrefix}-osca_id_number`"
                        v-model="form.osca_id_number"
                        type="text"
                        maxlength="45"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.osca_id_number }"
                        @input="errors.osca_id_number = ''"
                    >
                    <p v-if="errors.osca_id_number" class="rbim-error">{{ errors.osca_id_number }}</p>
                </div>
            </template>
            <div v-if="sociocivicRelevance.barangay_voter">
                <label class="rbim-label" :for="`${idPrefix}-is_registered_barangay_voter`">
                    Registered Barangay Voter<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-is_registered_barangay_voter`"
                    v-model="form.is_registered_barangay_voter"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.is_registered_barangay_voter }"
                    @change="errors.is_registered_barangay_voter = ''"
                >
                    <option value="">Select voter status</option>
                    <option value="Yes">Yes</option>
                    <option value="No">No</option>
                </select>
                <p v-if="errors.is_registered_barangay_voter" class="rbim-error">{{ errors.is_registered_barangay_voter }}</p>
            </div>
            <div v-if="sociocivicRelevance.barangay_voter && form.is_registered_barangay_voter === 'Yes'">
                <label class="rbim-label" :for="`${idPrefix}-registered_barangay_voter`">
                    Barangay Where Registered<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <LookupCombobox
                    :model-value="form.registered_barangay_voter_id"
                    :options="voterBarangayOptions"
                    :search="searchVoterBarangays"
                    :display-value="form.registered_barangay_voter"
                    label=""
                    placeholder="Search barangay"
                    :input-id="`${idPrefix}-registered_barangay_voter`"
                    :error="errors.registered_barangay_voter"
                    hint="Search the barangay registry. The list includes the city or municipality."
                    required
                    @update:model-value="selectVoterBarangay"
                />
            </div>
        </template>

        <template v-else-if="section === 'migration'">
            <div>
                <BirthDateField
                    v-model="form.date_of_transfer_in_brgy"
                    label="Date of Transfer into Barangay"
                    :input-id="`${idPrefix}-date_of_transfer_in_brgy`"
                    placeholder="MM/YYYY"
                    precision="month"
                    required
                    :disabled="form.since_birth === true"
                    :max="todayIso"
                    :show-age="false"
                    :error="errors.date_of_transfer_in_brgy"
                />
                <label class="mt-2 flex items-center gap-2 text-sm font-medium text-slate-700">
                    <input
                        :id="`${idPrefix}-since_birth`"
                        type="checkbox"
                        class="h-4 w-4 rounded border-slate-400 text-brand focus:ring-brand"
                        :checked="form.since_birth === true"
                        @change="setSinceBirth($event.target.checked)"
                    >
                    Since Birth
                </label>
            </div>
            <div>
                <label class="rbim-label">Length of Stay in the Barangay</label>
                <input
                    type="text"
                    class="rbim-input bg-slate-50"
                    :value="migrationClassification.stayLabel || '—'"
                    disabled
                >
                <p class="mt-1 text-xs text-slate-500">Automatically calculated from the date of transfer.</p>
            </div>
            <div>
                <label class="rbim-label">Type of Resident</label>
                <input
                    type="text"
                    class="rbim-input bg-slate-50"
                    :value="migrationClassification.typeLabel || '—'"
                    disabled
                >
            </div>
            <template v-if="migrationClassification.migrantOrTransient">
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-reason_for_leaving_id`">
                        Reason for Leaving Previous Residence<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="`${idPrefix}-reason_for_leaving_id`"
                        v-model="form.reason_for_leaving_id"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.reason_for_leaving_id }"
                        @change="errors.reason_for_leaving_id = ''"
                    >
                        <option value="">Select reason for leaving</option>
                        <option v-for="option in migrantReasonsForLeaving" :key="option.id" :value="option.id">{{ option.label }}</option>
                    </select>
                    <p v-if="errors.reason_for_leaving_id" class="rbim-error">{{ errors.reason_for_leaving_id }}</p>
                </div>
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-reason_for_transfer_id`">
                        Reason for Transferring in this Barangay<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="`${idPrefix}-reason_for_transfer_id`"
                        v-model="form.reason_for_transfer_id"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.reason_for_transfer_id }"
                        @change="errors.reason_for_transfer_id = ''"
                    >
                        <option value="">Select reason for transferring</option>
                        <option v-for="option in migrantReasonsForTransfer" :key="option.id" :value="option.id">{{ option.label }}</option>
                    </select>
                    <p v-if="errors.reason_for_transfer_id" class="rbim-error">{{ errors.reason_for_transfer_id }}</p>
                </div>
                <div>
                    <label class="rbim-label" :for="`${idPrefix}-will_return_to_previous_residence`">
                        Plan to Return to Previous Residence<span class="rbim-required" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="`${idPrefix}-will_return_to_previous_residence`"
                        :value="booleanSelectValue(form.will_return_to_previous_residence)"
                        class="rbim-input"
                        :class="{ 'rbim-input-error': errors.will_return_to_previous_residence }"
                        @change="form.will_return_to_previous_residence = parseBoolean($event.target.value); delete errors.will_return_to_previous_residence"
                    >
                        <option value="">Select plan to return</option>
                        <option value="true">Yes</option>
                        <option value="false">No</option>
                    </select>
                    <p v-if="errors.will_return_to_previous_residence" class="rbim-error">{{ errors.will_return_to_previous_residence }}</p>
                </div>
                <div v-if="form.will_return_to_previous_residence === true">
                    <BirthDateField
                        v-model="form.duration_of_stay"
                        label="Until When Does the Resident Intend to Stay"
                        :input-id="`${idPrefix}-duration_of_stay`"
                        placeholder="MM/YYYY"
                        precision="month"
                        required
                        :max="intendStayMax"
                        :show-age="false"
                        :error="errors.duration_of_stay"
                    />
                    <p v-if="!errors.duration_of_stay" class="rbim-hint">Must be after the date of transfer.</p>
                </div>
            </template>
        </template>

        <template v-else-if="section === 'ctc'">
            <div>
                <label class="rbim-label" :for="`${idPrefix}-has_valid_ctc`">
                    Has Valid Community Tax Certificate<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-has_valid_ctc`"
                    :value="booleanSelectValue(form.has_valid_ctc)"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.has_valid_ctc }"
                    @change="form.has_valid_ctc = parseBoolean($event.target.value)"
                >
                    <option value="">Select CTC status</option>
                    <option value="true">Yes</option>
                    <option value="false">No</option>
                </select>
                <p v-if="errors.has_valid_ctc" class="rbim-error">{{ errors.has_valid_ctc }}</p>
            </div>
            <div v-if="form.has_valid_ctc === true">
                <label class="rbim-label" :for="`${idPrefix}-ctc_issued_here`">
                    Community Tax Certificate Issued Here<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <select
                    :id="`${idPrefix}-ctc_issued_here`"
                    :value="booleanSelectValue(form.ctc_issued_here)"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.ctc_issued_here }"
                    @change="form.ctc_issued_here = parseBoolean($event.target.value)"
                >
                    <option value="">Select where issued</option>
                    <option value="true">Yes</option>
                    <option value="false">No</option>
                </select>
                <p v-if="errors.ctc_issued_here" class="rbim-error">{{ errors.ctc_issued_here }}</p>
            </div>
        </template>

        <template v-else-if="section === 'skills'">
            <div>
                <label class="rbim-label" :for="`${idPrefix}-skills_development_training`">
                    Skills Development Training<span class="rbim-required" aria-hidden="true">*</span>
                </label>
                <input
                    :id="`${idPrefix}-skills_development_training`"
                    v-model="form.skills_development_training"
                    type="text"
                    maxlength="60"
                    class="rbim-input"
                    :class="{ 'rbim-input-error': errors.skills_development_training }"
                    @input="errors.skills_development_training = ''"
                >
                <p v-if="errors.skills_development_training" class="rbim-error">{{ errors.skills_development_training }}</p>
            </div>
            <LookupCombobox
                v-model="form.skill_type_id"
                v-model:query="form.skill_type_name"
                :options="lookups.skillType ?? []"
                :input-id="`${idPrefix}-skill_type`"
                label="Skill Type"
                placeholder="Search or type a skill type"
                required
                can-create
                :limit="5"
                :error="errors.skill_type_id || errors.skill_type"
                hint="Choose from the list, or type a new name and press Enter to add it."
                @create="(name) => createLookup('skillType', () => lookupService.createSkillType({ skill_type: name }), 'skill_type_id', 'skill_type_name', 'skill_type_id')"
            />
        </template>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import BirthDateField from '@/components/BirthDateField.vue';
import LookupCombobox from '@/components/LookupCombobox.vue';
import { extractErrorMessage } from '@/services/http';
import * as lookupService from '@/services/lookupService';
import { classifyMigrationForm, transferMonthFromDate } from '@/utils/migration';
import {
    educationFieldRelevance,
    hasDisability,
    isEnrollmentStatusEnrolled,
    isFamilyPlanningNone,
    isNotApplicableLookup,
    isNotApplicableSchoolLvl,
    isRegisteredSoloParent,
    lookupById,
    schoolLvlIdForHighestEducation,
    sociocivicFieldRelevance,
    sourceOfIncomeSkipsWorkDetails,
} from '@/utils/residentProfiling';
import {
    digitsOnly,
    formatDecimalAmount,
    formatSoloParentId,
    NCSC_RRN_MAX_DIGITS,
    NCSC_RRN_MIN_DIGITS,
    PWD_ID_DIGITS,
    SOLO_PARENT_ID_PLACEHOLDER,
} from '@/utils/validation';

const props = defineProps({
    section: {
        type: String,
        required: true,
    },
    form: {
        type: Object,
        required: true,
    },
    errors: {
        type: Object,
        default: () => ({}),
    },
    lookups: {
        type: Object,
        default: () => ({}),
    },
    resident: {
        type: Object,
        default: () => ({}),
    },
    location: {
        type: Object,
        default: () => ({ barangay: '', city: '' }),
    },
    idPrefix: {
        type: String,
        default: 'section',
    },
});

const todayIso = new Date().toISOString().slice(0, 10);
const intendStayMax = `${new Date().getFullYear() + 30}-12-01`;

const educationRelevance = computed(() => educationFieldRelevance(props.resident));

const educationEnrolled = computed(() => (
    isEnrollmentStatusEnrolled(lookupById(props.lookups.currentEnrollmentStatus, props.form.current_enrollement_status_id))
));

const enrolledSchoolLevels = computed(() => (
    (props.lookups.schoolLvl ?? []).filter((option) => !isNotApplicableSchoolLvl(option))
));

const schoolBarangayOptions = computed(() => {
    const id = Number(props.form.place_of_school_brgy_id);
    const label = String(props.form.place_of_school_label ?? '').trim();

    if (!Number.isInteger(id) || id <= 0 || label === '') {
        return [];
    }

    return [{ id, label }];
});

function selectSchoolBarangay(id) {
    props.form.place_of_school_brgy_id = id || '';

    if (!id) {
        props.form.place_of_school_label = '';
    }

    delete props.errors.place_of_school_brgy_id;
}

function rememberSchoolBarangayLabel(label) {
    if (props.form.place_of_school_brgy_id) {
        props.form.place_of_school_label = label;
    }
}

function searchSchoolBarangays(term) {
    return lookupService.searchBarangays(term);
}

const schoolError = ref('');

const schoolOptions = computed(() => {
    const id = Number(props.form.school_id);
    const label = String(props.form.school_label ?? '').trim();

    if (!Number.isInteger(id) || id <= 0 || label === '') {
        return [];
    }

    return [{ id, label }];
});

function selectSchool(id) {
    props.form.school_id = id || '';

    if (!id) {
        props.form.school_label = '';
    }

    schoolError.value = '';
    delete props.errors.school_id;
}

function rememberSchoolLabel(label) {
    if (props.form.school_id) {
        props.form.school_label = label;
    }
}

function searchSchools(term) {
    return lookupService.searchSchools(term);
}

async function addSchool(name) {
    schoolError.value = '';

    try {
        const item = await lookupService.createSchool(name);
        props.form.school_id = item.id;
        props.form.school_label = item.label;
        delete props.errors.school_id;
    } catch (err) {
        schoolError.value = err?.response?.data?.errors?.school_name?.[0]
            ?? err?.response?.data?.message
            ?? 'Unable to add this school.';
    }
}

const voterBarangayResults = ref([]);

const voterBarangayOptions = computed(() => {
    const id = Number(props.form.registered_barangay_voter_id);
    const name = String(props.form.registered_barangay_voter ?? '').trim();

    if (!Number.isInteger(id) || id <= 0 || name === '') {
        return [];
    }

    return [{ id, label: name, barangay_name: name }];
});

function searchVoterBarangays(term) {
    return lookupService.searchBarangays(term).then((items) => {
        voterBarangayResults.value = items;

        return items;
    });
}

function selectVoterBarangay(id) {
    const option = voterBarangayResults.value.find((item) => Number(item.id) === Number(id))
        ?? voterBarangayOptions.value.find((item) => Number(item.id) === Number(id));

    props.form.registered_barangay_voter_id = id || '';
    props.form.registered_barangay_voter = option?.barangay_name || '';
    delete props.errors.registered_barangay_voter;
}

function applyEducationSchoolLevel() {
    if (props.section !== 'education') {
        return;
    }

    if (educationEnrolled.value) {
        const highest = lookupById(props.lookups.highestLvlOfEduc, props.form.highest_lvl_of_educ_id);
        props.form.school_lvl_id = schoolLvlIdForHighestEducation(highest, enrolledSchoolLevels.value) || '';
        return;
    }

    if (props.form.current_enrollement_status_id) {
        props.form.school_lvl_id = '';
    }
}

function watchFieldErrors(fields) {
    fields.forEach(({ value, errorKeys, section }) => {
        watch(
            value,
            (newValue, oldValue) => {
                if (section && props.section !== section) return;
                if (newValue === oldValue) return;

                const hasValue =
                    typeof newValue === 'boolean' ||
                    (newValue !== null &&
                     newValue !== undefined &&
                     String(newValue).trim() !== '');

                if (hasValue) {
                    errorKeys.forEach((key) => {
                        delete props.errors[key];
                    });
                }
            }
        );
    });
}

watchFieldErrors([
    // INFANT HEALTH

    // Place of Delivery
    {
        section: 'infant_health',
        value: () => props.form.place_of_delivery_id,
        errorKeys: ['place_of_delivery_id', 'place_of_delivery'],
    },
    {
        section: 'infant_health',
        value: () => props.form.place_of_delivery_name,
        errorKeys: ['place_of_delivery_id', 'place_of_delivery'],
    },

    // Birth Attendant
    {
        section: 'infant_health',
        value: () => props.form.birth_attendant_id,
        errorKeys: ['birth_attendant_id', 'birth_attendant'],
    },
    {
        section: 'infant_health',
        value: () => props.form.birth_attendant_name,
        errorKeys: ['birth_attendant_id', 'birth_attendant'],
    },

    // Immunization
    {
        section: 'infant_health',
        value: () => props.form.immunization_id,
        errorKeys: ['immunization_id', 'immunization'],
    },
    {
        section: 'infant_health',
        value: () => props.form.immunization_name,
        errorKeys: ['immunization_id', 'immunization'],
    },

    // HEALTH AND SKILLS

    // Health Insurance
    {
        value: () => props.form.health_insurance_id,
        errorKeys: ['health_insurance_id', 'health_insurance'],
    },
    {
        value: () => props.form.health_insurance,
        errorKeys: ['health_insurance_id', 'health_insurance'],
    },

    // Facility Visited Past 12 Months
    {
        value: () => props.form.facility_visited_past_12mos_id,
        errorKeys: ['facility_visited_past_12mos_id', 'facility_visited_past_12mos'],
    },
    {
        value: () => props.form.facility_visited_past_12mos,
        errorKeys: ['facility_visited_past_12mos_id', 'facility_visited_past_12mos'],
    },

    // Facility Visit Reason
    {
        value: () => props.form.facility_visit_reason_id,
        errorKeys: ['facility_visit_reason_id', 'facility_visit_reason'],
    },
    {
        value: () => props.form.facility_visit_reason,
        errorKeys: ['facility_visit_reason_id', 'facility_visit_reason'],
    },

    // Disability
    {
        value: () => props.form.disability_id,
        errorKeys: ['disability_id', 'disability'],
    },
    {
        value: () => props.form.disability,
        errorKeys: ['disability_id', 'disability'],
    },

    // Date of Transfer in Barangay
    {
        value: () => props.form.date_of_transfer_in_brgy,
        errorKeys: ['date_of_transfer_in_brgy'],
    },

    // Duration of Stay
    {
        value: () => props.form.duration_of_stay,
        errorKeys: ['duration_of_stay'],
    }, 

    // CTC
    {
        section: 'ctc',
        value: () => props.form.has_valid_ctc,
        errorKeys: ['has_valid_ctc'],
    },
    {
        section: 'ctc',
        value: () => props.form.ctc_issued_here,
        errorKeys: ['ctc_issued_here'],
    },

    // Skills
    {
        section: 'skills',
        value: () => props.form.skills_development_training,
        errorKeys: ['skills_development_training'],
    },
]);

watch(
    () => [
        props.section,
        props.form.highest_lvl_of_educ_id,
        props.form.current_enrollement_status_id,
        educationEnrolled.value,
        enrolledSchoolLevels.value,
    ],
    applyEducationSchoolLevel,
);

const migrantReasonsForLeaving = computed(() => (
    (props.lookups.reasonForLeaving ?? []).filter((option) => !isNotApplicableLookup(option))
));

const migrantReasonsForTransfer = computed(() => (
    (props.lookups.reasonForTransfer ?? []).filter((option) => !isNotApplicableLookup(option))
));

const economicSkipsWorkDetails = computed(() => (
    Boolean(props.form.source_of_income_id)
        && sourceOfIncomeSkipsWorkDetails(props.form.source_of_income_id, props.lookups.sourceOfIncome)
));

const economicShowsWorkDetails = computed(() => (
    Boolean(props.form.source_of_income_id) && !economicSkipsWorkDetails.value
));

const familyPlanningIsNone = computed(() => (
    isFamilyPlanningNone(lookupById(props.lookups.familyPlanningMethod, props.form.family_planning_method_id))
));

const showsIntentionToUseFp = computed(() => (
    Boolean(props.form.family_planning_method_id) && familyPlanningIsNone.value
));

watch(
    () => [props.section, props.form.family_planning_method_id, familyPlanningIsNone.value],
    () => {
        if (props.section !== 'women_health' || familyPlanningIsNone.value) {
            return;
        }

        props.form.have_intention_to_use_fp = true;
        delete props.errors.have_intention_to_use_fp;
    },
);

const hasNoPregnancies = computed(() => (
    props.form.number_pregnancies !== ''
        && props.form.number_pregnancies !== null
        && props.form.number_pregnancies !== undefined
        && Number(props.form.number_pregnancies) === 0
));

watch(
    () => [props.section, hasNoPregnancies.value],
    () => {
        if (props.section !== 'women_health' || !hasNoPregnancies.value) {
            return;
        }

        props.form.living_children = 0;
        delete props.errors.living_children;
    },
    { immediate: true },
);

const facilityVisitedHasValue = computed(() => (
    Boolean(props.form.facility_visited_past_12mos_id)
        || Boolean(String(props.form.facility_visited_name ?? '').trim())
));

const facilityVisitedIsNone = computed(() => (
    isNotApplicableLookup(lookupById(props.lookups.facilityVisited ?? [], props.form.facility_visited_past_12mos_id))
        || isNotApplicableLookup(props.form.facility_visited_name)
));

const showsFacilityVisitReason = computed(() => (
    facilityVisitedHasValue.value && !facilityVisitedIsNone.value
));

watch(
    () => [props.section, showsFacilityVisitReason.value],
    () => {
        if (props.section !== 'health' || showsFacilityVisitReason.value) {
            return;
        }

        props.form.facility_visit_reason_id = '';
        props.form.facility_visit_reason_name = '';
        delete props.errors.facility_visit_reason_id;
        delete props.errors.facility_visit_reason;
    },
);

const showsPwdId = computed(() => (
    hasDisability(
        lookupById(props.lookups.disability ?? [], props.form.disability_id)?.label
            ?? props.form.disability_name
            ?? '',
    )
));

const sociocivicRelevance = computed(() => sociocivicFieldRelevance(props.resident));

const soloParentIsRegistered = computed(() => (
    isRegisteredSoloParent(props.form.solo_parent_status_id, props.lookups.soloParentStatus ?? [])
));

const migrationClassification = computed(() => classifyMigrationForm(props.form, {
    dateOfBirth: props.resident?.date_of_birth,
}));

function setSinceBirth(checked) {
    props.form.since_birth = checked;

    if (checked) {
        props.form.date_of_transfer_in_brgy = transferMonthFromDate(props.resident?.date_of_birth);
        delete props.errors.date_of_transfer_in_brgy;

        return;
    }

    props.form.date_of_transfer_in_brgy = '';
    delete props.errors.date_of_transfer_in_brgy;
}

watch(
    () => [props.section, props.form.since_birth, props.resident?.date_of_birth],
    () => {
        if (props.section !== 'migration' || props.form.since_birth !== true) {
            return;
        }

        const birth = transferMonthFromDate(props.resident?.date_of_birth);

        if (birth && props.form.date_of_transfer_in_brgy !== birth) {
            props.form.date_of_transfer_in_brgy = birth;
        }
    },
    { immediate: true },
);

watch(
    () => [props.section, props.form.will_return_to_previous_residence, migrationClassification.value.migrantOrTransient],
    () => {
        if (props.section !== 'migration') {
            return;
        }

        if (migrationClassification.value.migrantOrTransient && props.form.will_return_to_previous_residence === true) {
            return;
        }

        if (props.form.duration_of_stay) {
            props.form.duration_of_stay = '';
        }

        delete props.errors.duration_of_stay;
    },
);

function booleanSelectValue(value) {
    if (value === true) {
        return 'true';
    }

    if (value === false) {
        return 'false';
    }

    return '';
}

function parseBoolean(value) {
    if (value === 'true') {
        return true;
    }

    if (value === 'false') {
        return false;
    }

    return '';
}

async function createLookup(listKey, createFn, idField, nameField, errorField) {
    try {
        const item = await createFn();

        if (!Array.isArray(props.lookups[listKey])) {
            props.lookups[listKey] = [];
        }

        if (!props.lookups[listKey].some((option) => Number(option.id) === Number(item.id))) {
            props.lookups[listKey].push(item);
        }

        props.form[idField] = item.id;
        props.form[nameField] = item.label;
        delete props.errors[errorField];
        delete props.errors[idField];
    } catch (err) {
        props.errors[errorField] = extractErrorMessage(err, 'Unable to add this value.');
    }
}

async function createDisability(name) {
    return createLookup(
        'disability',
        () => lookupService.createDisability({ disability: name }),
        'disability_id',
        'disability_name',
        'disability_id',
    );
}
</script>

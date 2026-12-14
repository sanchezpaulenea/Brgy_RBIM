export const VOTER_MIN_AGE = 18;
export const SK_VOTER_MIN_AGE = 15;
export const SK_VOTER_MAX_AGE = 30;

/**
 * Voting flags from age. Only active residents are flagged.
 * Regular voters are 18 and above; SK voters are 15 to 30.
 */
export function votingFlags(age, residentStatus = 'Active') {
    const years = age === null || age === undefined || age === '' ? null : Number(age);
    const active = !residentStatus || String(residentStatus).trim().toLowerCase() === 'active';

    if (!active || years === null || Number.isNaN(years)) {
        return { voter: false, sk: false };
    }

    return {
        voter: years >= VOTER_MIN_AGE,
        sk: years >= SK_VOTER_MIN_AGE && years <= SK_VOTER_MAX_AGE,
    };
}

export function votingLabel(age, residentStatus = 'Active') {
    const flags = votingFlags(age, residentStatus);
    const labels = [];

    if (flags.voter) {
        labels.push('Eligible to vote');
    }

    if (flags.sk) {
        labels.push('Eligible to vote SK');
    }

    return labels.length ? labels.join(' · ') : 'Not eligible';
}

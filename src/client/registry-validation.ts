/**
 * Extracts a human-readable error message from a standard OceanViewFlats API JSON payload.
 * Backend `send_json_response(false, ...)` emits `error` (and optional `errors[]`),
 * while legacy or custom responses may populate `message`.
 */
export function extractApiErrorMessage(
	payload: unknown,
	fallback: string,
): string {
	if (payload && typeof payload === "object") {
		const record = payload as Record<string, unknown>;
		if (typeof record.error === "string" && record.error.trim()) {
			return record.error.trim();
		}
		if (Array.isArray(record.errors)) {
			for (const entry of record.errors) {
				if (typeof entry === "string" && entry.trim()) {
					return entry.trim();
				}
			}
		}
		if (typeof record.message === "string" && record.message.trim()) {
			return record.message.trim();
		}
	}
	return fallback;
}

/**
 * Counts Unicode code points (characters) in a string.
 */
export function countCharacters(value: string): number {
	return Array.from(value).length;
}

export function isValidGuestNameLength(
	firstName: string,
	lastName: string,
): boolean {
	const combined = `${firstName.trim()} ${lastName.trim()}`.trim();
	const len = countCharacters(combined);
	return len >= 2 && len <= 100;
}

export function isValidGuestAge(rawAge: string): boolean {
	const trimmed = rawAge.trim();
	if (!/^\d{1,3}$/.test(trimmed)) {
		return false;
	}
	const parsed = Number.parseInt(trimmed, 10);
	return parsed >= 0 && parsed <= 120;
}

export function isValidGuestDocNumLength(docNum: string): boolean {
	const len = countCharacters(docNum.trim());
	return len >= 2 && len <= 50;
}

export function isValidGuestPhoneLength(phone: string): boolean {
	const len = countCharacters(phone.trim());
	return len >= 6 && len <= 30;
}

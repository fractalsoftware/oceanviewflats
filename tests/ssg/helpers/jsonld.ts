export const collectNodesByType = (
	root: unknown,
	type: string,
): Record<string, unknown>[] => {
	const found: Record<string, unknown>[] = [];
	const visit = (value: unknown): void => {
		if (Array.isArray(value)) {
			for (const entry of value) {
				visit(entry);
			}
			return;
		}
		if (value !== null && typeof value === "object") {
			const record = value as Record<string, unknown>;
			const nodeType = record["@type"];
			if (
				nodeType === type ||
				(Array.isArray(nodeType) && nodeType.includes(type))
			) {
				found.push(record);
			}
			for (const child of Object.values(record)) {
				visit(child);
			}
		}
	};
	visit(root);
	return found;
};

export function filterPromptKitTemplates(templates = [], query = '') {
    const needle = String(query || '').trim().toLocaleLowerCase();
    const items = Array.isArray(templates) ? [...templates] : [];

    const sorted = items.sort((first, second) => (
        String(first?.title || '').localeCompare(
            String(second?.title || ''),
            undefined,
            { sensitivity: 'base' }
        )
    ));

    if (!needle) {
        return sorted;
    }

    return sorted.filter((template) => (
        [
            template?.title,
            template?.description,
            template?.category?.title,
        ]
            .filter(Boolean)
            .join(' ')
            .toLocaleLowerCase()
            .includes(needle)
    ));
}

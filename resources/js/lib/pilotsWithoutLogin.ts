/** "Dagwar", "Dagwar and Observer81", "Dagwar, Observer81 and 2 more" */
export function namesText(names: readonly string[]): string {
    if (names.length <= 2) return names.join(' and ');
    const more = names.length - 2;
    return more === 1 ? `${names[0]}, ${names[1]} and ${names[2]}` : `${names[0]}, ${names[1]} and ${more} more`;
}

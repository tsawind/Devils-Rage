import { describe, expect, it } from 'vitest';
import { namesText } from './pilotsWithoutLogin';

describe('namesText', () => {
    it('names them without getting long', () => {
        expect(namesText(['Dagwar'])).toBe('Dagwar');
        expect(namesText(['Dagwar', 'Observer81'])).toBe('Dagwar and Observer81');
        expect(namesText(['Dagwar', 'Observer81', 'Observer83'])).toBe('Dagwar, Observer81 and Observer83');
        expect(namesText(['Dagwar', 'Observer81', 'Observer83', 'Observer86'])).toBe('Dagwar, Observer81 and 2 more');
    });
});

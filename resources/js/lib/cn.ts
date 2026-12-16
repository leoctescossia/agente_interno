import clsx, { type ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';

/** Junta classes e resolve conflitos do Tailwind (a última vence: `w-full` + `w-48` = `w-48`). */
export function cn(...values: ClassValue[]): string {
    return twMerge(clsx(values));
}

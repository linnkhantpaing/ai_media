import type { MessageKey } from '@/lib/i18n';

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** Checks the sign-in fields before anything is sent, so an empty or malformed form never reaches the server. */
export function loginErrors(data: { email: string; password: string }, t: (key: MessageKey) => string): Partial<Record<'email' | 'password', string>> {
    const errors: Partial<Record<'email' | 'password', string>> = {};
    const email = data.email.trim();
    if (!email) errors.email = t('emailRequired');
    else if (!EMAIL.test(email)) errors.email = t('emailInvalid');
    if (!data.password) errors.password = t('passwordRequired');
    return errors;
}

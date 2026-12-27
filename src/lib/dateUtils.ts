/**
 * Date and Timezone Utilities for Surest Plug
 * Authority: Africa/Lagos (WAT, UTC+1)
 */

export const LAGOS_TIMEZONE = 'Africa/Lagos';

/**
 * Returns a 'YYYY-MM-DD' calendar date string for the given ISO/date string or Date object in Africa/Lagos.
 */
export function getLagosDateString(dateInput?: string | number | Date): string {
  const date = typeof dateInput === 'string' && /^\\d{4}-\\d{2}-\\d{2}[ T]\\d{2}:\\d{2}:\\d{2}$/.test(dateInput.trim())
    ? new Date(dateInput.trim().replace(' ', 'T') + '+01:00')
    : dateInput ? new Date(dateInput) : new Date();
  if (isNaN(date.getTime())) return '';

  return new Intl.DateTimeFormat('en-CA', {
    timeZone: LAGOS_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).format(date); // en-CA outputs YYYY-MM-DD
}

/**
 * Checks whether a given timestamp falls on the current calendar day in Africa/Lagos.
 */
export function isTodayInLagos(dateInput?: string | number | Date): boolean {
  if (!dateInput) return false;
  const targetDateStr = getLagosDateString(dateInput);
  const todayLagosStr = getLagosDateString(new Date());
  return targetDateStr === todayLagosStr;
}

/**
 * Formats a currency amount into Nigerian Naira string.
 * Example: 125500 -> "₦125,500.00"
 */
export function formatNaira(amount: number): string {
  const safeAmount = isNaN(amount) ? 0 : amount;
  return '₦' + safeAmount.toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  });
}


/**
 * Format MySQL timestamps as Nigeria local time, independent of the viewer's device timezone.
 * Naive MySQL DATETIME values are treated as Africa/Lagos; ISO timestamps retain their offset.
 */
export function formatLagosDateTime(value?: string | number | Date | null): string {
  if (value === null || value === undefined || value === '') return '—';
  let date: Date;
  if (typeof value === 'string' && /^\\d{4}-\\d{2}-\\d{2}[ T]\\d{2}:\\d{2}:\\d{2}$/.test(value.trim())) {
    date = new Date(value.trim().replace(' ', 'T') + '+01:00');
  } else {
    date = new Date(value);
  }
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-NG', {
    timeZone: LAGOS_TIMEZONE, year: 'numeric', month: 'short', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hour12: true
  }).format(date);
}

export function formatLagosDate(value?: string | number | Date | null): string {
  if (value === null || value === undefined || value === '') return '—';
  let date: Date;
  if (typeof value === 'string' && /^\\d{4}-\\d{2}-\\d{2}[ T]\\d{2}:\\d{2}:\\d{2}$/.test(value.trim())) {
    date = new Date(value.trim().replace(' ', 'T') + '+01:00');
  } else {
    date = new Date(value);
  }
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-NG', {
    timeZone: LAGOS_TIMEZONE, year: 'numeric', month: 'short', day: '2-digit'
  }).format(date);
}

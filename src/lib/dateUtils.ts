/**
 * Date and Timezone Utilities for Surest Plug
 * Authority: Africa/Lagos (WAT, UTC+1)
 */
export const LAGOS_TIMEZONE = 'Africa/Lagos';
/** Interpret timezone-naive MySQL DATETIME strings as Lagos wall time. */
export function parseLagosDateTime(dateInput?: string | number | Date): Date {
  if (dateInput instanceof Date) return new Date(dateInput.getTime());
  if (typeof dateInput === 'number') return new Date(dateInput);
  if (typeof dateInput !== 'string' || !dateInput.trim()) return new Date(NaN);
  const value = dateInput.trim();
  const sqlDate = value.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/);
  if (sqlDate) {
    const [, year, month, day, hour = '00', minute = '00', second = '00'] = sqlDate;
    return new Date(Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour) - 1, Number(minute), Number(second)));
  }
  return new Date(value);
}
export function getLagosDateString(dateInput?: string | number | Date): string {
  const date = dateInput === undefined ? new Date() : parseLagosDateTime(dateInput);
  if (isNaN(date.getTime())) return '';
  const parts = new Intl.DateTimeFormat('en-GB', {timeZone:LAGOS_TIMEZONE,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date);
  const values = Object.fromEntries(parts.map(part => [part.type,part.value]));
  return values.year + '-' + values.month + '-' + values.day;
}
export function isTodayInLagos(dateInput?: string | number | Date): boolean {
  if (dateInput === undefined || dateInput === null || dateInput === '') return false;
  const targetDate = parseLagosDateTime(dateInput);
  return !isNaN(targetDate.getTime()) && getLagosDateString(targetDate) === getLagosDateString();
}
export function formatLagosDate(dateInput?: string | number | Date): string {
  const date = dateInput === undefined ? new Date() : parseLagosDateTime(dateInput);
  if (isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-GB',{timeZone:LAGOS_TIMEZONE,day:'2-digit',month:'short',year:'numeric'}).format(date);
}
export function formatLagosDateTime(dateInput?: string | number | Date): string {
  const date = dateInput === undefined ? new Date() : parseLagosDateTime(dateInput);
  if (isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-GB',{timeZone:LAGOS_TIMEZONE,day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',hour12:true}).format(date);
}
export function formatLagosTime(dateInput?: string | number | Date): string {
  const date = dateInput === undefined ? new Date() : parseLagosDateTime(dateInput);
  if (isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-GB',{timeZone:LAGOS_TIMEZONE,hour:'2-digit',minute:'2-digit',hour12:true}).format(date);
}
export function formatNaira(amount: number): string {
  const safeAmount = isNaN(amount) ? 0 : amount;
  return '₦' + safeAmount.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
}

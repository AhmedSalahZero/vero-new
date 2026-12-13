const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec']

// The date box took whatever it could from a text it does not know: 2026-09 became February 2026, 13/2026 January.
// Only 09/2026 or Sep-2026 is a month, anything else is refused (null) and the box keeps its date. The box reads the
// text after every key, so a year of two digits would turn 09/2026 into September 2020 on the way.
export function readMonth(text) {
  const [, month, year] = text.trim().match(/^(\d{1,2}|[a-z]{3})[/\- ](\d{4})$/i) ?? []
  if (!month) {
    return null
  }
  const monthIndex = /\d/.test(month) ? Number(month) - 1 : MONTHS.indexOf(month.toLowerCase())
  if (monthIndex < 0 || monthIndex > 11) {
    return null
  }
  return new Date(Number(year), monthIndex, 1)
}

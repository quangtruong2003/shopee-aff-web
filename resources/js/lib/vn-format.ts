const vndNumber = new Intl.NumberFormat('vi-VN')
const vnDateFormatter = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Ho_Chi_Minh',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
})
const vnTimeFormatter = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Ho_Chi_Minh',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
})

const SQL_DATETIME = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?$/
const DATE_ONLY = /^(\d{4})-(\d{2})-(\d{2})$/

export function formatVnd(amount: number): string {
    return vndNumber.format(Math.trunc(amount)) + ' đ'
}

export function formatSignedVnd(amount: number): string {
    const sign = amount > 0 ? '+' : amount < 0 ? '−' : ''
    return sign + formatVnd(Math.abs(amount))
}

export function parseDateSafe(value: string | number | Date | null | undefined): Date | null {
    if (value === null || value === undefined || value === '') return null
    if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value
    if (typeof value === 'number') {
        const ms = value < 1e12 ? value * 1000 : value
        const date = new Date(ms)
        return Number.isNaN(date.getTime()) ? null : date
    }

    const trimmed = value.trim()
    if (!trimmed) return null

    // iOS Safari rejects space-separated SQL timestamps ("YYYY-MM-DD HH:MM:SS").
    // Treat naive SQL timestamps from the backend as UTC before converting to Asia/Ho_Chi_Minh.
    const sqlMatch = SQL_DATETIME.exec(trimmed)
    if (sqlMatch) {
        const [, year, month, day, hour, minute, second = '00'] = sqlMatch
        const date = new Date(`${year}-${month}-${day}T${hour}:${minute}:${second}Z`)
        return Number.isNaN(date.getTime()) ? null : date
    }

    const dateOnlyMatch = DATE_ONLY.exec(trimmed)
    if (dateOnlyMatch) {
        const [, year, month, day] = dateOnlyMatch
        const date = new Date(`${year}-${month}-${day}T00:00:00+07:00`)
        return Number.isNaN(date.getTime()) ? null : date
    }

    const parsed = new Date(trimmed)
    return Number.isNaN(parsed.getTime()) ? null : parsed
}

export function formatVnDateTime(value: string | number | Date | null | undefined, fallback = 'Chưa có'): string {
    const date = parseDateSafe(value)
    if (!date) return fallback
    return vnTimeFormatter.format(date) + ' · ' + vnDateFormatter.format(date)
}

export function formatVnDate(value: string | number | Date | null | undefined, fallback = 'Chưa có'): string {
    const date = parseDateSafe(value)
    if (!date) return fallback
    return vnDateFormatter.format(date)
}

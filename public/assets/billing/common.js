export const periods = [
    ['monthly', 'month_price', '1 个月', '1 month'],
    ['quarterly', 'quarter_price', '3 个月', '3 months'],
    ['half_yearly', 'half_year_price', '6 个月', '6 months'],
    ['yearly', 'year_price', '1 年', '1 year'],
    ['two_yearly', 'two_year_price', '2 年', '2 years'],
    ['three_yearly', 'three_year_price', '3 年', '3 years'],
    ['onetime', 'onetime_price', '一次性', 'One-time'],
];

export function dataSize(bytes) {
    if (bytes <= 0) return '0 GB';
    const scale = Math.max(0, Math.min(4, Math.floor(Math.log2(bytes) / 10)));
    const value = (bytes / 1024 ** scale).toLocaleString(undefined, {maximumFractionDigits: 2});
    return value + ' ' + ['B', 'KB', 'MB', 'GB', 'TB'][scale];
}

export function deadline(timestamp, t) {
    return timestamp == null
        ? t('长期有效', 'No expiry')
        : new Date(timestamp * 1000).toLocaleString(undefined, {dateStyle: 'medium', timeStyle: 'short'});
}

export function packTerm(days, t) {
    return days ? t(`${days} 天有效`, `Valid for ${days} days`) : t('永久有效', 'No expiry');
}

/**
 * Días de vacaciones que corresponden según la tabla LFT y la antigüedad.
 *
 * Quien aún no cumple su primer año genera la PARTE PROPORCIONAL de los días
 * del primer año (Luis 2026-12-07: "hay personas que entraron a mediados de
 * este año y el sistema dice que tienen 12 días… solo debería de la parte
 * proporcional"). Antes se redondeaba a 1 año y le daba los 12 completos a
 * todo nuevo ingreso. Se cuentan solo días completos generados (hacia abajo).
 *
 * @param {string} hireDate  Fecha de ingreso (YYYY-MM-DD).
 * @param {Array<{years_of_service:number, vacation_days:number}>} table
 * @param {Date} [today]
 * @returns {{years:number, days:number, proportional:boolean, months:number}|null}
 */
export function vacationEntitlement(hireDate, table, today = new Date()) {
    if (!hireDate || !table?.length) return null;
    const [y, m, d] = String(hireDate).slice(0, 10).split('-').map(Number);
    const hire = new Date(y, m - 1, d);

    let years = today.getFullYear() - hire.getFullYear();
    const monthDiff = today.getMonth() - hire.getMonth();
    if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < hire.getDate())) {
        years--;
    }

    const sorted = [...table].sort((a, b) => a.years_of_service - b.years_of_service);
    const daysFor = (n) => {
        let days = sorted[0]?.vacation_days || 12;
        for (const entry of sorted) {
            if (entry.years_of_service <= n) days = entry.vacation_days;
        }
        return days;
    };

    if (years < 1) {
        const elapsed = Math.max(0, Math.floor((today - hire) / 86400000));
        const months = Math.max(0, Math.floor(elapsed / 30.4375));
        return {
            years: 0,
            months,
            proportional: true,
            days: Math.floor((daysFor(1) * elapsed) / 365),
        };
    }

    return { years, months: 0, proportional: false, days: daysFor(years) };
}

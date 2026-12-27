
/**
 * When window.cashierCashupRequireOnHand is true, prompt for counted cash before Z-report.
 * @returns {Promise<{cashOnHand: number, overShort: number}|null>}
 */
function promptCashierCashOnHand(tillSystem, labelDate) {
    if (!window.cashierCashupRequireOnHand) {
        return Promise.resolve({ cashOnHand: tillSystem, overShort: 0 });
    }
    const expectedLabel = 'N$ ' + (Number(tillSystem) || 0).toFixed(2);
    const dateLabel = labelDate || '';
    return Swal.fire({
        title: '<h1 class="text-2xl font-bold text-teal-700 mb-4">Cash Up' + (dateLabel ? ' — ' + dateLabel : '') + '</h1>',
        html: `
            <div class="space-y-4 text-left">
                <p class="text-sm text-gray-600">Count the cash in the till and enter the actual amount. System expected: <strong>${expectedLabel}</strong></p>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2" for="cashierActualCashInTill">Actual cash on hand:</label>
                    <input type="number"
                           id="cashierActualCashInTill"
                           min="0"
                           step="0.01"
                           class="w-full px-4 py-2 border-2 border-teal-100 rounded-xl focus:border-teal-500 focus:ring-2 focus:ring-teal-200 text-base font-medium"
                           placeholder="0.00">
                </div>
            </div>
        `,
        showCancelButton: true,
        reverseButtons: true,
        confirmButtonText: 'Continue',
        allowOutsideClick: false,
        preConfirm: () => {
            const actualAmount = parseFloat(document.getElementById('cashierActualCashInTill').value);
            if (isNaN(actualAmount) || actualAmount < 0) {
                Swal.showValidationMessage('Please enter a valid cash amount');
                return false;
            }
            return { actualAmount };
        }
    }).then((result) => {
        if (!result.isConfirmed) {
            return null;
        }
        const cashOnHand = parseFloat(result.value.actualAmount);
        const overShort = cashOnHand - (Number(tillSystem) || 0);
        return { cashOnHand, overShort };
    });
}
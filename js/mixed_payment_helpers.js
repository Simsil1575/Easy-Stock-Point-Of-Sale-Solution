/**
 * Mixed cash + EFT helpers (change, sale EFT allocation for reporting).
 */
(function (global) {
    function roundMoney(n) {
        return Math.round(n * 100) / 100;
    }

    function mixedPaymentEftCeiling(amountDue, cash) {
        return Math.max(0, roundMoney(amountDue - (cash || 0)));
    }

    function mixedPaymentEftExcess(amountDue, cash, eft) {
        const ceiling = mixedPaymentEftCeiling(amountDue, cash);
        return Math.max(0, roundMoney(eft - ceiling));
    }

    function mixedPaymentEftForSale(amountDue, cash, eftTendered) {
        const ceiling = mixedPaymentEftCeiling(amountDue, cash);
        return roundMoney(Math.min(eftTendered || 0, ceiling));
    }

    function mixedPaymentCashChange(amountDue, cash, eft) {
        return Math.max(0, roundMoney(cash + eft - amountDue));
    }

    global.MixedPaymentHelpers = {
        roundMoney,
        mixedPaymentEftCeiling,
        mixedPaymentEftExcess,
        mixedPaymentEftForSale,
        mixedPaymentCashChange,
    };
})(typeof window !== 'undefined' ? window : globalThis);

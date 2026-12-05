import React, { useState } from 'react';
import { useLanguage } from 'app/state/language';
import { useCommission } from 'app/state/site-data';
import { useUserBalance } from 'app/state/payment';
import { ModalTopup } from 'app/features/user/payments/ModalTopup';
import { sprintf } from 'app/shared/lib/sprintf';
import style from './PaymentBlock.module.scss';

function PaymentBlock({
  visibleBlockPayment,
  orderPrice,
  onConfirm,
  onCancel
}) {
  const text = useLanguage();
  const { commission } = useCommission();
  const { balance, isLoading: isBalanceLoading } = useUserBalance();

  const [selectedMode, setSelectedMode] = useState('');
  const [isVisibleModalTopup, setVisibleModalTopup] = useState(false);

  const isBalanceOK = (
    selectedMode !== 'platform' ||
    balance.available >= orderPrice
  );

  if (!visibleBlockPayment) {
    return null;
  }

  return (
    <>
      {isVisibleModalTopup && (
        <ModalTopup onClose={()=>setVisibleModalTopup(false)} onSuccess={null} />
      )}

      <div className={style.blockPayment_wrap}>
        {!isBalanceOK ? (
          <div className={style.error}>
            {sprintf(text('Please top up your balance by %.2f rubles'), orderPrice - balance.available)}
          </div>
        ) : null}

        {selectedMode === 'direct' ? (
          <div className={style.error}>{text('Pay the contractor in person')}</div>
        ) : null}

        {selectedMode === 'platform' && isBalanceOK ? (
          <div className={style.error}>
            {sprintf(text('%.2f rubles will be deducted from your balance'), orderPrice)}{' '}
          </div>
        ) : null}

        <div className={style.blockPayment}>
          <div
            className={style.close}
            onClick={onCancel}
          >
            <img src="/img/close.svg" alt="" />
          </div>

          <h2>{text('Payment')}</h2>
          <div className={style.row}>
            <div className={style.block_v2}>
              <p>{text('Pay through the website')}</p>
              <div className={style.radio}>
                <input
                  type="radio"
                  id="inputSite"
                  name="radioPayments"
                  value="platform"
                  checked={selectedMode === 'platform'}
                  onChange={(e) => setSelectedMode(e.target.value)}
                />
                <label htmlFor="inputSite">{sprintf(text('Balance: %.2f₽'), balance.available)}</label>
              </div>
              <p>{text('Standard risk-free deal price')}</p>
              <p className={style.mini_text}>
                {sprintf(text(
                  'A %.2f% fee applies when topping up your wallet. The price in the performer response already includes the commission.',
                ), commission.deal)}
              </p>
            </div>

            <div
              className={style.block}
              style={{ position: 'relative', top: '35px' }}
            >
              <div className={style.radio}>
                <input
                  type="radio"
                  id="inputCash"
                  name="radioPayments"
                  value="direct"
                  checked={selectedMode === 'direct'}
                  onChange={(e) => setSelectedMode(e.target.value)}
                />
                <label htmlFor="inputCash">{text('Cash payment')}</label>
              </div>
              <p className={style.mini_text}>
                {text('Pay the performer directly')} <br />
                {text('No guarantees or compensation from Elitegig: you negotiate conditions and payment method directly with the performer.')}
              </p>
            </div>
          </div>

          {isBalanceOK ?
            <button
              type="button"
              className={style.button_go}
              disabled={!selectedMode || isBalanceLoading}
              onClick={() => onConfirm?.(selectedMode)}
            >
              {text('Continue')}
            </button>
          :
            <button
              type="button"
              className={style.button_go}
              onClick={()=>setVisibleModalTopup(true)}
            >
              {text('Top up balance')}
            </button>
          }
        </div>
      </div>
    </>
  );
}

export default PaymentBlock;

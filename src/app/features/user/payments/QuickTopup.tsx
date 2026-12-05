import { useState, useRef, useEffect } from 'react';
import { useLanguage } from 'app/state/language';
import { useUserBalance } from 'app/state/payment';
import { ModalTopup } from './ModalTopup';
import { sprintf } from 'app/shared/lib/sprintf';
import style from './QuickTopup.module.scss';

type QuickTopupProps = {
  price: number;
  onSuccess?: () => void;
  onCancel?: () => void;
};

export function QuickTopup({
  price,
  onSuccess,
  onCancel
}: QuickTopupProps) {
  const text = useLanguage();
  const { balance, isLoading: isBalanceLoading } = useUserBalance();
  const [isVisibleModalTopup, setVisibleModalTopup] = useState(false);
  const ref = useRef({
    onSuccess: null as (() => void) | null | undefined,
    fired: false
  });

  ref.current.onSuccess = onSuccess;

  useEffect(() => {
    if (!isBalanceLoading && balance.available >= price &&!ref.current.fired) {
      ref.current.onSuccess?.();
      ref.current.fired = true;
    }
  }, [isBalanceLoading, balance.available, price]);

  if (balance.available >= price) {
    return null;
  }

  return (
    <>
      {isVisibleModalTopup && (
        <ModalTopup onClose={()=>setVisibleModalTopup(false)} onSuccess={null} />
      )}

      <div className={style.block_wrap}>
        <div className={style.block}>
          <div
            className={style.close}
            onClick={onCancel}
          >
            <img src="/img/close.svg" alt="" />
          </div>

          <h2>{text('Payment')}</h2>
          <div className={style.row}>
            {sprintf(text('Please top up your balance by %.2f rubles'), price - balance.available)}
          </div>

          <div className={style.row}>
            <button
              type="button"
              className={style.button_go}
              disabled={isBalanceLoading}
              onClick={()=>setVisibleModalTopup(true)}
            >
              {text('Top up balance')}
            </button>
            <button
              type="button"
              className={style.button_go}
              onClick={onCancel}
            >
              {text('Cancel')}
            </button>
          </div>
        </div>
      </div>
    </>
  );
}

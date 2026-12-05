import { useRef, useId, useState, useLayoutEffect } from 'react';

import { useLanguage } from 'app/state/language';
import { useCommission } from 'app/state/site-data';
import { useCreateDeposit } from 'app/state/payment';
import style from './ModalTopup.module.css';

export function ModalTopup({
  onSuccess,
  onClose
}) {
  const text = useLanguage();
  const { commission, isLoading: isCommissionLoading } = useCommission();
  const { createDeposit, isPending, refetchBalance } = useCreateDeposit();

  const parentRef = useRef(null);
  const stateRef = useRef({
    container: null,
    refetchBalance: null,
    onSuccess: null,
    onClose: null,
    isFetching: false
  });
  const containerId = useId();

  // На всякий случай сохраняем колбэки в ref, так как они передаются дальше в виджет
  // и не обновляются на каждый рендер
  stateRef.current.refetchBalance = refetchBalance;
  stateRef.current.onSuccess = onSuccess;
  stateRef.current.onClose = onClose;
  if (!stateRef.current.container) {
    const container = document.createElement('div');
    container.id = containerId;
    container.className = style.yookassa_widget_container;
    stateRef.current.container = container;
  }

  const [amount, setAmount] = useState('');
  const [netAmount, setNetAmount] = useState(0);
  const [errorMessage, setErrorMessage] = useState('');
  const [showYooKassaWidget, setShowYooKassaWidget] = useState(false);

  // Чтобы виджет случайно не пропал с экрана
  useLayoutEffect(() => {
    const container = stateRef.current.container;
    if (parentRef.current && parentRef.current !== container.parentNode) {
      parentRef.current.appendChild(container);
    }
  });

  const handleAmountChange = (e) => {
    const value = e.target.value;
    // Разрешаем только цифры и одну точку для десятичных значений
    if (/^\d*(\.\d{0,2})?$/.test(value) || value === '') {
      setAmount(value);
      setNetAmount(Math.round(value * (100 - commission.deposit)) / 100);
      setErrorMessage('');
    }
  };

  const handleClose = () => {
    stateRef.current.onClose?.();
    setAmount('');
    setErrorMessage('');
    setShowYooKassaWidget(false);
  };

  const handleTopup = async () => {
    if (stateRef.current.isFetching) return;

    const parsedAmount = parseFloat(amount);
    if (isNaN(parsedAmount) || parsedAmount <= 0) {
      setErrorMessage('Please enter valid top up amount.');
      return;
    }
    const creditedAmount = Math.round(parsedAmount * (100 - commission.deposit)) / 100;
    if (creditedAmount < 10 || creditedAmount > 150000) {
      setErrorMessage('Top-up limits notice');
      return;
    }
    if (!window.YooMoneyCheckoutWidget) {
      setErrorMessage('YooKassa not initialized.');
      return;
    }
    setErrorMessage('');

    try {
      stateRef.current.isFetching = true;
      const { yookassaToken } = await createDeposit(parsedAmount);

      if (yookassaToken) {
        const widget = new window.YooMoneyCheckoutWidget({
          confirmation_token: yookassaToken,
          return_url: null,
          error_callback: (error) => {
            setErrorMessage(error);
            setShowYooKassaWidget(false);
          }
        });

        widget.on('success', () => {
          stateRef.current.refetchBalance();
          stateRef.current.onSuccess?.();
          handleClose();
          widget.destroy();
        });
        widget.on('fail', () => {
          setErrorMessage('Payment failed. Please try again.');
          setShowYooKassaWidget(false); // Вернуться к вводу суммы
          widget.destroy();
        });
        stateRef.current.container.innerHTML = '';

        setShowYooKassaWidget(true);
        widget.render(containerId);
      }
    }
    catch(e) {
      const error = e.message ?? String(e);
      setErrorMessage(error);
      setShowYooKassaWidget(false);
    }
    finally {
      setTimeout(() => stateRef.current.isFetching = false, 100);  // даём время реакту обновить UI
    }
  };

  return (
    <div className={style.wrap}>
      <div className={style.block}>
        <div className={style.close} onClick={handleClose}>
          <img src="/img/close.svg" alt={text('Close')} />
        </div>

        {isCommissionLoading
        ?  <p>{text('Loading...')}</p>
        : (
          <>
            {!showYooKassaWidget && (
              <>
                <h2 className={style.heading}>{text('Top up balance')}</h2>
                <div className={style.icon}>
                  <input
                    type="text"
                    className={style.input_balance}
                    placeholder={text('Enter amount')}
                    value={amount}
                    onChange={handleAmountChange}
                  />
                  <p>{`${text('After commission')} ${netAmount}`}</p>
                  {errorMessage && <p className={style.error_message}>{text(errorMessage)}</p>}
                </div>
                <div className={style.buttons}>
                  <button className={style.button} onClick={handleTopup} disabled={isPending}>
                    {text('Top up')}
                  </button>
                  <button className={style.button_back} onClick={handleClose}>
                    {text('Cancel')}
                  </button>
                </div>
              </>
            )}
            <div style={!showYooKassaWidget ? {display: 'none'} : {}}>
              <h2 className={style.heading}>{text('YooKassa payment')}</h2>
              <div ref={parentRef} />
            </div>
          </>
        )}
      </div>
    </div>
  );
}

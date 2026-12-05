import { useRef, useId, useState, useLayoutEffect } from 'react';

import CONFIG from 'config';
import { useLanguage } from 'app/state/language';
import { useCommission } from 'app/state/site-data';
import { useCreateWithdraw, TransactionStatus } from 'app/state/payment';
import style from "./ModalWithdraw.module.css";

export function ModalWithdraw({
  userBalance,
  onSuccess,
  onClose
}) {
  const text = useLanguage();
  const { commission, isLoading: isCommissionLoading } = useCommission();
  const { createWithdraw } = useCreateWithdraw();

  const parentRef = useRef(null);
  const stateRef = useRef({
    container: null,
    createWithdraw: null,
    onSuccess: null,
    onClose: null,
    isFetching: false
  });
  const containerId = useId();

  // На всякий случай сохраняем колбэки в ref, так как они передаются дальше в виджет
  // и не обновляются на каждый рендер
  stateRef.current.createWithdraw = createWithdraw;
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
      setNetAmount(Math.round(parseFloat(value || 0) * (100 - commission.withdraw)) / 100);
      setErrorMessage('');
    }
  };

  const handleClose = () => {
    stateRef.current.onClose?.();
    setAmount('');
    setErrorMessage('');
    setShowYooKassaWidget(false);
  };

  const handleWithdraw = async () => {
    const parsedAmount = parseFloat(amount);
    if (isNaN(parsedAmount) || parsedAmount <= 0) {
      setErrorMessage('Please enter valid withdrawal amount.');
      return;
    }
    // Вычисляем сумму, которую пользователь получит после вычета комиссии
    const receivedAmount = Math.round(parsedAmount * (100 - commission.withdraw)) / 100;

    if (receivedAmount < 10) {
      setErrorMessage('Minimum withdrawal amount is 10 RUB.');
      return;
    }
    if (receivedAmount > 150000) {
      setErrorMessage('Maximum withdrawal amount is 150000 RUB.');
      return;
    }
    if (parsedAmount > userBalance) {
      setErrorMessage('Withdrawal amount cannot exceed your balance.');
      return;
    }
    if (!window.PayoutsData) {
      setErrorMessage('YooKassa not initialized.');
      return;
    }
    setErrorMessage('');

    const widget = new window.PayoutsData({
      type: 'payout',
      account_id: CONFIG.YOOKASSA.agentId,
      async success_callback({payout_token, first6, last4, card_type}) {
        if (stateRef.current.isFetching) return;
        widget.clearListeners();
        try {
          stateRef.current.isFetching = true;
          const result = await stateRef.current.createWithdraw({
            amount: parsedAmount,
            payoutToken: payout_token,
            cardType: card_type,
            cardFirst6: first6,
            cardLast4: last4
          });
          if (result.status === TransactionStatus.Failed) {
            throw new Error('Payout failed. Please try again.');
          }
          else {
            stateRef.current.onSuccess?.();
            handleClose();
          }
        }
        catch(e) {
          const error = e.message ?? String(e);
          setErrorMessage(error);
          setShowYooKassaWidget(false); // Вернуться к вводу суммы
        }
        finally {
          stateRef.current.isFetching = false;
        }
      },
      error_callback(error) {
        setErrorMessage(`yookassa.${String(error)}`);
        setShowYooKassaWidget(false);
        widget.clearListeners();
      }
    });

    stateRef.current.container.innerHTML = '';
    setShowYooKassaWidget(true);
    widget.render(containerId);
  };

  return (
    <div className={style.wrap}>
      <div className={style.block}>
        <div className={style.close} onClick={handleClose}>
          <img src="/img/close.svg" alt={text('Close')} />
        </div>

        {isCommissionLoading
        ? <p>{text('Loading...')}</p>
        : (
          <>
            {!showYooKassaWidget && (
              <div className={style.wrap_block} style={{ flexDirection: 'column', alignItems: 'center', gap: '20px' }}>
                <h2 className={style.heading}>{text('Withdrawal Confirmation')}</h2>
                <p>{text('Current balance')}: {userBalance} ₽</p>
                <div className={style.icon}>
                  <input
                    type="text"
                    className={style.input_balance}
                    placeholder={text('Enter amount')}
                    value={amount}
                    onChange={handleAmountChange}
                  />
                  <p>{`${text('After commission')} ${netAmount} ₽`}</p>
                </div>
                {errorMessage && <p className={style.error}>{text(errorMessage)}</p>}
                <div className={style.buttons}>
                  <button className={style.button} onClick={handleWithdraw}>
                    {text('Withdraw')}
                  </button>
                  <button className={style.button_back} onClick={handleClose}>
                    {text('Cancel')}
                  </button>
                </div>
              </div>
            )}
            <div style={!showYooKassaWidget ? {display: 'none'} : {}}>
              <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', gap: '20px' }}>
                <h2 className={style.heading}>{text('YooKassa Withdrawal')}</h2>
                <div ref={parentRef} />
              </div>
            </div>
          </>
        )}
      </div>
    </div>
  );
}

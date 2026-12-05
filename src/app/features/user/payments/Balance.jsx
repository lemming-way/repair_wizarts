import { useState } from 'react';
import Pagination from 'react-bootstrap/Pagination';

import { useLanguage } from 'app/state/language';
import { useUser } from 'app/state/user';
import { useYooKassaWidget, useUserBalance, useTransactions, transactionStatusString, transactionTypeString } from 'app/state/payment';
import { formatDateTime } from 'app/shared/lib/formatDate';
import { ModalTopup } from './ModalTopup';
import { ModalWithdraw } from './ModalWithdraw';

import style from './Balance.module.css';

const HISTORY_DEFAULT_PAGE_SIZE = 10;

export default function BalanceClient() {
  useYooKassaWidget();
  const text = useLanguage();
  const { user, isLoading: isUserLoading } = useUser();
  const { balance, isLoading: isBalanceLoading } = useUserBalance();

  const [isVisibleModalTopup, setInputModalTopup] = useState(false);
  const [isVisibleModalWithdraw, setInputModalWithdraw] = useState(false);

  const [currentPage, setCurrentPage] = useState(1);
  const itemsPerPage = HISTORY_DEFAULT_PAGE_SIZE;

  const [startDate, setStartDate] = useState(() => {
    const now = new Date();
    const date = new Date(
      now.getFullYear(),
      now.getMonth() - 1,
      now.getDate() + 1,
      0, 0, 0, 0
    );
    if (date.getMonth() === now.getMonth() && date.getDate() > 1) date.setDate(1);
    date.setMinutes(-date.getTimezoneOffset());
    return date.toISOString().slice(0, 10);
  });
  const [endDate, setEndDate] = useState(() => {
    const date = new Date();
    date.setHours(0);
    date.setSeconds(0, 0);
    date.setMinutes(-date.getTimezoneOffset());
    return date.toISOString().slice(0, 10);
  });
  const [selectedType, setSelectedType] = useState('');

  const startDateAsDate = startDate.match(/^\d+-\d+-\d+$/) ? new Date(`${startDate}T00:00:00`) : null;
  const endDateAsDate = endDate.match(/^\d+-\d+-\d+$/) ? new Date(`${endDate}T00:00:00`) : null;
  endDateAsDate.setDate(endDateAsDate.getDate() + 1);
  const { count, transactions, isLoading: isTransactionsLoading } = useTransactions(
    startDateAsDate,
    endDateAsDate,
    selectedType,
    (currentPage - 1) * itemsPerPage,
    itemsPerPage
  );

  const totalPages = Math.max(1, Math.ceil(count / itemsPerPage));

  if (!isUserLoading && !user.id) {
    return null;
  }

  if (isUserLoading || isBalanceLoading) return (
    <div className={style.main}>
      <h3 className={style.heading}>Баланс</h3>
      <p>{text('Loading...')}</p>
    </div>
  );

  return (
    <>
      {isVisibleModalTopup && (
        <ModalTopup onClose={()=>setInputModalTopup(false)} onSuccess={null} />
      )}

      {isVisibleModalWithdraw && (
        <ModalWithdraw userBalance={balance.available} onClose={()=>setInputModalWithdraw(false)} onSuccess={null} />
      )}

      <div className={style.main}>
        <h3 className={style.heading}>Баланс</h3>

        <div className={style.wrap_row1}>
          <div>
            <p className={style.balance}>{balance.available}</p>
            <p className={style.balance_reserved}>{`${balance.reserved} ${text('Reserved')}`}</p>
          </div>
          <div className={style.buttons_row}>
            <button className={style.button}
              onClick={() => setInputModalTopup(true)}
            >
              Пополнить баланс
            </button>
            <button
              className={style.button_back}
              onClick={() => setInputModalWithdraw(true)}
            >
              Вывести средства
            </button>
          </div>
        </div>

        <div className={style.wrap_row2}>
          <input
            className={style.input_date}
            type="date"
            value={startDate}
            onChange={(e) => {
              const val = e.target.value.trim();
              if (val !== startDate) {
                setStartDate(val);
                setCurrentPage(1);
              }
            }}
          />
          <input
            className={style.input_date}
            type="date"
            value={endDate}
            onChange={(e) => {
              const val = e.target.value.trim();
              if (val !== endDate) {
                setEndDate(val);
                setCurrentPage(1);
              }
            }}
          />
          <select
            className={style.select}
            value={selectedType}
            onChange={(e) => {
              setSelectedType(e.target.value);
              setCurrentPage(1);
            }}
          >
            <option value="">{text('All transactions')}</option>
            <option value="topup">{text('Balance top-up')}</option>
            <option value="withdrawal">{text('Balance withdrawal')}</option>
            <option value="payment">{text('Order payment')}</option>
            <option value="revenue">{text('Order revenue')}</option>
            <option value="commission">{text('Service fee')}</option>
          </select>
        </div>

        <div className={style.wrap_row3}>
          <p>Дата</p>
          <p className={style.decr_width}>Операция</p>
          <p>Начислено</p>
          <p>Списано</p>
          <p>Комиссия</p>
          <p>Состояние</p>
        </div>

        {isTransactionsLoading ? (
          <p style={{ padding: '1rem' }}>Загрузка</p>
        ) : transactions.length === 0 ? (
          <p style={{ padding: '1rem' }}>Нет подходящих операций</p>
        ) : (
          transactions.map(item => (
            <div key={item.id} className={style.order_row_v2}>
              <p>
                <span style={{ whiteSpace: 'nowrap' }}>{formatDateTime(item.time)}</span>
              </p>
              <p className={style.decr_width}>{text(transactionTypeString[item.type])}</p>
              <p className={style.table__price}>{item.inflow} ₽</p>
              <p className={style.table__price}>{item.outflow} ₽</p>
              <p className={style.table__price}>{item.commission} ₽</p>
              <div>
                <div className={`${style.status} ${style[item.status]}`}>{text(transactionStatusString[item.status])}</div>
              </div>
            </div>
          ))
        )}

        {totalPages > 1 && (
          <div style={{ display: 'flex', justifyContent: 'center' }}>
            <Pagination>
              {Array.from({length: totalPages}, (_, number) => (
                <Pagination.Item
                  key={number + 1}
                  active={number + 1 === currentPage}
                  onClick={() => setCurrentPage(number + 1)}
                >
                  {number + 1}
                </Pagination.Item>
              ))}
            </Pagination>
          </div>
        )}
      </div>
    </>
  );
};

import { post } from './request';

type BalanceRecord = {
  /** баланс */
  sum?: number;
  /** зарезервированный баланс */
  reserved?: number;
};

export function getUserBalance() {
  const payload = {is_var: 1, s_t_data: { action: 'getUserBalance' }};
  return post<BalanceRecord>('script/template/repair_api', payload);
}

type YookassaPaymentResponse = {
  /** ID транзакции */
  transaction: number;
  /** Токен виджета YooKassa */
  yookassaToken: string;
};

export function createYookassaPayment(amount: number) {
  const payload = {is_var: 1, s_t_data: {
    action: 'createYookassaPayment',
    amount
  }};
  return post<YookassaPaymentResponse>('script/template/repair_api', payload);
}

export const TransactionStatus = {
  Pending: 1,
  Completed: 2,
  Failed: 3
} as const;

// eslint-disable-next-line @typescript-eslint/no-redeclare
export type TransactionStatus = typeof TransactionStatus[keyof typeof TransactionStatus];

export const TransactionType = {
  Deposit: 1,
  Withdraw: 2,
  Reserve: 3,
  Unreserve: 4,
  Payment: 5,
  Commission: 6,
  Refund: 7,
  Transfer: 8
} as const;

// eslint-disable-next-line @typescript-eslint/no-redeclare
export type TransactionType = typeof TransactionType[keyof typeof TransactionType];

type YookassaPayoutResponse = {
  /** ID транзакции */
  transaction: number;
  /** Состояние транзакции */
  status: TransactionStatus;
};

export function createYookassaPayout(amount: number, token: string, cardNumber: string, cardType: string) {
  const payload = {
    is_var: 1,
    s_t_data: {
      action: 'createYookassaPayout',
      amount,
      token,
      cardNumber,
      cardType
    }
  };
  return post<YookassaPayoutResponse>('script/template/repair_api', payload);
}

type Transaction = {
  id: number;
  time: string;
  type: number;
  status: number;
  inflow: number;
  outflow: number;
  commission: number;
};

type TransactionsResponse = {
  count: number;
  transactions: Transaction[];
}

export function getTransactions(from: string, to: string, type: string, index: number, limit: number) {
  const payload = {
    is_var: 1,
    s_t_data: {
      action: 'getTransactions',
      from, to, type, index, limit
    }
  };
  return post<TransactionsResponse>('script/template/repair_api', payload);
}

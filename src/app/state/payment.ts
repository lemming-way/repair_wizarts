import { useEffect } from 'react';
import { Query, QueryClient, useQuery, useQueryClient, useMutation, keepPreviousData } from '@tanstack/react-query';

import CONFIG from 'config';
import { objectMapper } from 'app/shared/lib/objectMapper';
import * as PaymentAPI from './api/payment';
import { authorizedUserId } from './auth';
import { useUser } from './user';

const BALANCE_POLLING_INTERVAL = 2000;
const BALANCE_POLLING_ATTEMPTS = 15;
const DEFAULT_PAGE_SIZE = 25;

const EMPTY_ARRAY = Object.freeze([]);
const EMPTY_BALANCE = Object.freeze({
  available: 0,
  reserved: 0
});

type BalanceData = {
  available: number;
  reserved: number;
};

const balanceRefetchData = {
  userId: undefined as number | undefined,
  lastBalanceValue: NaN,
  refetchAttempts: 0
};

function refetchInterval(query: Query<BalanceData>) {
  const userId = query.queryKey[1] as number;
  if (userId !== balanceRefetchData.userId || balanceRefetchData.refetchAttempts <= 0) return false;
  return BALANCE_POLLING_INTERVAL;
}

export function useUserBalance() {
  const { user } = useUser();
  if (user.id !== balanceRefetchData.userId) {
    balanceRefetchData.userId = user.id;
    balanceRefetchData.lastBalanceValue = NaN;
    balanceRefetchData.refetchAttempts = 0;
  }
  const queryResult = useQuery({
    queryKey: [ 'user', user.id, 'balance' ],
    queryFn: async ({ client }) => {
      const result = await PaymentAPI.getUserBalance();
      if (user.id === balanceRefetchData.userId && Number.isFinite(result?.sum)) {
        if (balanceRefetchData.refetchAttempts > 0) {
          if (result.sum === balanceRefetchData.lastBalanceValue) balanceRefetchData.refetchAttempts--;
          else {
            balanceRefetchData.refetchAttempts = 0;
            client.invalidateQueries({ queryKey: ['user', user.id, 'transactions'] });
          }
        }
        balanceRefetchData.lastBalanceValue = result.sum!;
      }

      return {
        available: Number.isFinite(result?.sum) ? result.sum! : 0,
        reserved: Number.isFinite(result?.reserved) ? result.reserved! : 0
      };
    },
    staleTime: CONFIG.API?.balanceStaleTime ?? 900000,
    refetchInterval,
    enabled: !!user.id
  });

  return objectMapper(queryResult, {
    data: null,
    balance(target) { return target.data || EMPTY_BALANCE },
  });
}

export function invalidateBalance(userId: number, queryClient: QueryClient) {
  queryClient.invalidateQueries({ queryKey: ['user', userId, 'balance'] });
  queryClient.invalidateQueries({ queryKey: ['user', userId, 'transactions'] });
}

function refetchBalanceUntilChanged(userId: number, queryClient: QueryClient) {
  if (userId === balanceRefetchData.userId) {
    balanceRefetchData.refetchAttempts = BALANCE_POLLING_ATTEMPTS;
  }
  queryClient.invalidateQueries({ queryKey: ['user', userId, 'balance'] });
}

export function useYooKassaWidget() {
  useEffect(() => {
    const checkoutScript = document.querySelector(`script[src="${CONFIG.YOOKASSA.checkoutWidgetScript}"]`);
    if (!checkoutScript) {
      const script = document.createElement('script');
      script.src = CONFIG.YOOKASSA.checkoutWidgetScript;
      document.body.appendChild(script);
    }
    const payoutScript = document.querySelector(`script[src="${CONFIG.YOOKASSA.payoutWidgetScript}"]`);
    if (!payoutScript) {
      const script = document.createElement('script');
      script.src = CONFIG.YOOKASSA.payoutWidgetScript;
      document.body.appendChild(script);
    }
  }, []);
}

export const TransactionStatus = {
  Processing: 'processing',
  Succeeded: 'succeeded',
  Failed: 'failed'
} as const;

// eslint-disable-next-line @typescript-eslint/no-redeclare
export type TransactionStatus = typeof TransactionStatus[keyof typeof TransactionStatus];

export const transactionStatusString = {
  [TransactionStatus.Processing]: 'Processing',
  [TransactionStatus.Succeeded]: 'Succeeded',
  [TransactionStatus.Failed]: 'Failed',
};

export function useCreateDeposit() {
  const { user } = useUser();
  const client = useQueryClient();
  const mutation = useMutation({
    mutationFn: async (amount: number, { client }) => {
      if (!user.id) throw new Error('User must be authorized.');
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');
      const result = await PaymentAPI.createYookassaPayment(amount);
      return {
        transaction: Number.isFinite(result.transaction) ? result.transaction: 0,
        yookassaToken: String(result.yookassaToken ?? '')
      }
    }
  });

  return objectMapper(mutation, {
    mutate: null,
    mutateAsync: null,
    createDeposit: 'mutateAsync',
    refetchBalance() { return () => refetchBalanceUntilChanged(user.id, client); }
  });
}

type WithdrawData = {
  amount: number;
  payoutToken: string;
  cardType: string;
  cardFirst6: string;
  cardLast4: string;
};

export function useCreateWithdraw() {
  const { user } = useUser();
  const mutation = useMutation({
    mutationFn: async ({amount, payoutToken, cardType, cardFirst6, cardLast4}: WithdrawData, { client }) => {
      if (!user.id) throw new Error('User must be authorized.');
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');

      const cardNum = `${cardFirst6.slice(0, 4)} ${cardFirst6.slice(4, 6)}** **** ${cardLast4}`;
      const result = await PaymentAPI.createYookassaPayout(amount, payoutToken, cardNum, cardType);
      refetchBalanceUntilChanged(user.id, client);
      return {
        transaction: Number.isFinite(result.transaction) ? result.transaction : 0,
        status:
          result.status === PaymentAPI.TransactionStatus.Pending ? TransactionStatus.Processing :
          result.status === PaymentAPI.TransactionStatus.Completed ? TransactionStatus.Succeeded :
          result.status === PaymentAPI.TransactionStatus.Failed ? TransactionStatus.Failed :
          TransactionStatus.Processing
      };
    }
  });

  return objectMapper(mutation, { mutate: null, mutateAsync: null, createWithdraw: 'mutateAsync' });
}

export const TransactionType = {
  Topup: 'topup',
  Withdrawal: 'withdrawal',
  Payment: 'payment',
  PaymentRefund: 'payment_refund',
  Revenue: 'revenue',
  Commission: 'commission',
  CommissionRefund: 'commission_refund'
} as const;

// eslint-disable-next-line @typescript-eslint/no-redeclare
export type TransactionType = typeof TransactionType[keyof typeof TransactionType];
export type TransactionRequestType = 'all' | Exclude<TransactionType, typeof TransactionType['PaymentRefund' | 'CommissionRefund']>;

export const transactionTypeString = {
  [TransactionType.Topup]: 'Balance top-up',
  [TransactionType.Withdrawal]: 'Balance withdrawal',
  [TransactionType.Payment]: 'Order payment',
  [TransactionType.PaymentRefund]: 'Order payment refund',
  [TransactionType.Revenue]: 'Payout for order',
  [TransactionType.Commission]: 'Service fee',
  [TransactionType.CommissionRefund]: 'Service fee refund',
};

export type Transaction = {
  id: number;
  type: TransactionType;
  status: TransactionStatus;
  time: Date;
  inflow: number;
  outflow: number;
  commission: number;
};

type TransactionsData = {
  count: number;
  transactions: Transaction[];
};

export function useTransactions(
  from?: Date | null,
  to?: Date | null,
  type?: TransactionRequestType | null,
  index?: number | null,
  limit?: number | null
) {
  const now = new Date();
  if (!from || Number.isNaN(from.getTime())) {
    from = new Date(
      now.getFullYear(),
      now.getMonth() - 1,
      now.getDate() + 1,
      0, 0, 0, 0
    );
    if (from.getMonth() === now.getMonth() && from.getDate() > 1) from.setDate(1);
  }
  if (!to || Number.isNaN(to.getTime())) {
    to = new Date(
      now.getFullYear(),
      now.getMonth(),
      now.getDate() + 1,
      0, 0, 0, 0
    );
  }
  type ||= 'all';
  index ||= 0;
  limit ||= DEFAULT_PAGE_SIZE;

  const { user } = useUser();
  const queryResult = useQuery({
    queryKey: [ 'user', user.id, 'transactions', from.toISOString(), to.toISOString(), type, index, limit ],
    queryFn: async ({ client }) => {
      const result = await PaymentAPI.getTransactions(from.toISOString(), to.toISOString(), type, index, limit);
      const transactions = [] as Transaction[];

      for (const tr of result.transactions ?? []) {
        const id = Number.isFinite(tr.id) ? tr.id : 0;
        const type =
          tr.type === PaymentAPI.TransactionType.Deposit ? TransactionType.Topup :
          tr.type === PaymentAPI.TransactionType.Withdraw ? TransactionType.Withdrawal :
          tr.type === PaymentAPI.TransactionType.Reserve ? TransactionType.Payment :
          tr.type === PaymentAPI.TransactionType.Unreserve ? TransactionType.PaymentRefund :
          tr.type === PaymentAPI.TransactionType.Payment ? TransactionType.Revenue :
          tr.type === PaymentAPI.TransactionType.Commission ? TransactionType.Commission :
          tr.type === PaymentAPI.TransactionType.Refund ? TransactionType.CommissionRefund :
          null;
        const status =
          tr.status === PaymentAPI.TransactionStatus.Pending ? TransactionStatus.Processing :
          tr.status === PaymentAPI.TransactionStatus.Completed ? TransactionStatus.Succeeded :
          tr.status === PaymentAPI.TransactionStatus.Failed ? TransactionStatus.Failed :
          null;
        if (
          id && type && status && Number.isFinite(Date.parse(tr.time)) &&
          Number.isFinite(tr.inflow) && Number.isFinite(tr.outflow) && Number.isFinite(tr.commission)
        ) {
          transactions.push({
            id,
            type: type!,
            status: status!,
            time: new Date(tr.time),
            inflow: tr.inflow,
            outflow: tr.outflow,
            commission: tr.commission
          });
        }
      }

      const count = Number.isFinite(result.count) ? result.count : transactions.length;
      const queries = client.getQueryCache().findAll({
        queryKey: ['user', user.id, 'transactions', from.toISOString(), to.toISOString(), type],
        stale: false,
        fetchStatus: 'idle'   // Текущий запрос имеет статус 'fetching', поэтому не попадёт в выборку
      }) as Query<TransactionsData>[];
      for (const query of queries) {
        if (query.state.data && query.state.data.count !== count) {
          for (const query of queries) {
            client.invalidateQueries({
              queryKey: query.queryKey,
              exact: true
            });
          }
          break;
        }
      }

      return {
        count,
        transactions
      };
    },
    staleTime: CONFIG.API?.balanceStaleTime ?? 900000,
    placeholderData: keepPreviousData,
    enabled: !!user.id
  });

  return objectMapper(queryResult, {
    data: null,
    count(target) { return target.data?.count ?? 0 },
    transactions(target) { return target.data?.transactions || EMPTY_ARRAY as Readonly<Transaction[]>; }
  });
}

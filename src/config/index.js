/** @file Настройки и константы для сайта */

const CONFIG = {
  APP: {
    language: 'ru',
    currentCity: 169, // Санкт-Петербург
    'map:location': {
      latitude: 59.9311,
      longitude: 30.3609,
    }
  },

  SITE: {
    keywords: '',
    title: 'Заголовок сайта',
    description: 'Описание сайта'
  },

  API: {
    url: 'https://ibronevik.ru/taxi/c/tutor/api/v1/',
    //~ url: 'https://ibronevik.itest24.com/taxi_dev2/c/tutor/api/v1/',
    userDataStaleTime: 15 * 60000,
    filesStaleTime: 30 * 60000,
    ordersListRefetchTime: 2 * 60000,
    ordersDataRefetchTime: 5 * 60000,
    chatsDataRefetchTime: 5 * 60000,
    chatMessagesRefetchTime: 10000,
    balanceStaleTime: 5 * 60000,
    articlesStaleTime: 5 * 60000,
    // queryDefaultStaleTime,
    // queryDefaultRetry
  },

  YOOKASSA: {
    checkoutWidgetScript: 'https://yookassa.ru/checkout-widget/v1/checkout-widget.js',
    payoutWidgetScript: 'https://yookassa.ru/payouts-data/3.1.0/widget.js',
    agentId: '520367'    // идентификатор шлюза для выплат, не секретное значение
  },

  YMAPS: {
    apiKey: '21efa402-871b-49e3-b794-8f53bbd5fc49'
  }
}

export default CONFIG;

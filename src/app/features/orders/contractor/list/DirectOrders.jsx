import React, { useEffect, useState } from 'react';
import { Navigation } from 'swiper';
import { Swiper, SwiperSlide } from 'swiper/react';
import { useNavigate } from 'react-router-dom';

import { AnyImage, getKeyFor } from 'app/shared/ui';
import { QuickTopup } from 'app/features/user/payments/QuickTopup';
import { useLanguage } from 'app/state/language';
import { useCommission } from 'app/state/site-data';
import { useAcceptInvoice, useRejectInvoice, useAvailableOrders } from 'app/state/order';
import { useUser, useUsersByIds } from 'app/state/user';
import 'app/styles/legacy/applications.css';
import style from './DirectOrders/DirectOrders.module.css';

function DirectOrders() {
  const navigate = useNavigate();
  const text = useLanguage();
  const { user } = useUser();
  const { commission } = useCommission();

  const { orders, isLoading: isLoadingOrders } = useAvailableOrders(false, true);

  const clientIds = [...new Set(orders.map(order => order.clientId))];
  const { users: clients, isLoading: isLoadingClients } = useUsersByIds(clientIds);
  const clientsMap = new Map(clients.map(client => [client.id, client]));

  const [visibleTopup, setVisibleTopup] = useState(false);
  const [selectedOrder, setSelectedOrder] = useState(null);

  const { acceptInvoice } = useAcceptInvoice();
  const { rejectInvoice } = useRejectInvoice();
  const [activeTab, setActiveTab] = useState('mine');

  useEffect(() => {
    document.title = text('Applications');
  }, [text]);

  const doAcceptInvoice = async (order) => {
    setVisibleTopup(false);
    if (!order) return;
    try {
      await acceptInvoice(order.id);
      navigate(`/order/${order.id}/chat/${user.id}`);
    } catch (error) {
      console.error('Error accepting order:', error);
      // todo: Отобразить ошибку пользователю
    }
  };

  const handleAcceptOrder = (orderId) => {
    const order = orders.find(o => o.id === orderId);
    const client = clientsMap.get(order?.clientId);
    if (!user.id || !order || !client) {
      console.error('Data not loaded');
      return;
    }

    if (user.blackList?.includes(order.clientId) || client.blackList?.includes(user.id)) {
      console.error('Error accepting order: Blacklisted');
      // todo: Отобразить ошибку пользователю
      return;
    }

    if (order.paymentFlow === 'platform') {
      doAcceptInvoice(order);
    }
    else {
      setSelectedOrder(order);
      setVisibleTopup(true);
    }
  }

  const handleDeclineOrder = async (orderId) => {
    try {
      await rejectInvoice({ orderId, reason: '' });   // todo: Добавить заполнение причины отказа (опционально)
    } catch (error) {
      console.error('Error declining order:', error);
      // todo: Отобразить ошибку пользователю
    }
  };

  if (isLoadingOrders || isLoadingClients) {
    return <div className="mini-text"><h1>{text('Loading applications...')}</h1></div>;
  }

  return (
    <section className={style.page}>
      {visibleTopup &&
        <QuickTopup
          price={Math.round((selectedOrder?.desiredPrice ?? 0) * commission.deal) / 100}
          onSuccess={() => doAcceptInvoice(selectedOrder)}
          onCancel={() => setVisibleTopup(false)}
        />
      }

      <div className="mini-text">
        <h1>{text('Applications')}</h1>
      </div>
      <nav className={style.status_tabs} aria-label="Фильтр заявок">
        {[
          ['mine', 'Мои заявки'],
          ['completed', 'Выполнено'],
          ['canceled', 'Отменено'],
          ['all', 'Все'],
        ].map(([value, label]) => (
          <button
            key={value}
            type="button"
            className={`${style.status_tab} ${activeTab === value ? style.status_tab_active : ''}`}
            onClick={() => setActiveTab(value)}
          >
            {label}
          </button>
        ))}
      </nav>
      {orders.length === 0 && (
        <div className={style.empty_orders}>
          <img src="/img/robot.png" alt="" />
          <p className={style.heading}>{text('You have no applications yet')}</p>
          <p>{text('Submitted applications will appear on this page!')} </p>
        </div>
      )}

      <div className={style.orders}>
        {orders.map((order) => {
          const client = clientsMap.get(order.clientId);
          const productName = order.productName || text('Unknown service');
          const createdAt = new Date(order.createdAt).toLocaleDateString();
          const isBlacklisted = user.blackList?.includes(order.clientId) || client?.blackList?.includes(user.id);

          return (
            <details className={style.details} key={order.id}>
              <summary className={style.summary}>
                <div className={style.summary_row}>
                  <p>{client ? client.fullname : text('Unknown client')}</p>
                  <p>{createdAt}</p>
                </div>
                <div className={style.summary_row}>
                  <p>{productName}</p>
                  <p>
                    {text('Cost')}:{' '}
                    <span className={style.price}>
                      {order.desiredPrice}₽
                    </span>
                  </p>
                </div>
                <div className={style.summary_row}>
                  <div className={style.flex_empty}></div>
                  <div>
                    <img className={style.arrow} src="/img/bot.png" alt="" />
                  </div>
                </div>
              </summary>
              <div className={style.details_body}>
                {
                  order.services?.map((item,index) =>
                    <p key={index} className={style.text}>{item.service}</p>
                  )
                }
                <p className={style.text}>{order.description}</p>
                <div className={style.miniSwiperWrap}>
                  <Swiper
                    slidesPerView={4}
                    spaceBetween={30}
                    navigation={true}
                    modules={[Navigation]}
                    className={"miniSlider"}
                    breakpoints={{
                      0: { slidesPerView: 1 },
                      800: { slidesPerView: 1 },
                      1124: { slidesPerView: 1 },
                    }}
                  >
                    {order.attachments.map((id, index) => (
                      <SwiperSlide key={getKeyFor(id)} className={style.swiperSlide}>
                        <AnyImage src={id} alt={`${text('Image')} ${index + 1}`} />
                      </SwiperSlide>
                    ))}
                  </Swiper>
                </div>
                {!isBlacklisted &&
                  <div className={style.buttons_row}>
                    <div className={style.buttons}>
                      <button
                        className={style.button}
                        onClick={() => handleAcceptOrder(order.id)}
                      >
                        {text('Agree')}
                      </button>
                      <button
                        className={style.button_back}
                        onClick={() => handleDeclineOrder(order.id)}
                      >
                        {text('Decline')}
                      </button>
                      <button
                        className={style.button_back}
                        onClick={() => navigate(`/order/${order.id}/chat/${user.id}`)}
                      >
                        {text('Go to chat')}
                      </button>
                    </div>
                  </div>
                }
              </div>
            </details>
          );
        })}
      </div>
    </section>
  );
}

export default DirectOrders;

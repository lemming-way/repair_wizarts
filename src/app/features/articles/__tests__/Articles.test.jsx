import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';

import Articles from '../Articles';

jest.mock('app/state/articles', () => ({
  useArticles: () => ({
    data: [
      {
        id: 1,
        topicId: 1,
        topic: 'Ремонт бытовой техники',
        title: 'Чайник не включается',
        excerpt: 'Проверка чайника',
        coverUrl: null,
        author: { id: 0, name: 'Редакция', avatar: '', role: 0 },
        createdAt: '2026-11-04T10:00:00Z',
        updatedAt: null,
        commentsCount: 0,
      },
      {
        id: 3,
        topicId: 2,
        topic: 'Ремонт другой техники',
        title: 'Статья без автора',
        excerpt: 'Проверка отсутствующего автора',
        coverUrl: null,
        author: null,
        createdAt: '2026-11-04T10:00:00Z',
        updatedAt: null,
        commentsCount: 0,
      },
      {
        id: 2,
        topicId: 3,
        topic: 'Ремонт смартфонов',
        title: 'Смартфон не заряжается',
        excerpt: 'Проверка смартфона',
        coverUrl: null,
        author: { id: 3, name: 'Мастер', avatar: '', role: 2 },
        createdAt: '2026-11-04T10:00:00Z',
        updatedAt: null,
        commentsCount: 0,
      },
    ],
    isLoading: false,
    isError: false,
    error: null,
    refetch: jest.fn(),
  }),
}));

describe('Articles catalog', () => {
  it('opens the mobile filters panel and closes it after selecting a filter', async () => {
    render(
      <MemoryRouter
        future={{
          v7_startTransition: true,
          v7_relativeSplatPath: true,
        }}
      >
        <Articles />
      </MemoryRouter>,
    );

    const toggle = screen.getByRole('button', { name: /^Фильтры/ });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');

    await userEvent.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'true');

    await userEvent.click(screen.getByRole('button', { name: /Ремонт смартфонов/ }));
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
  });

  it('filters articles by author together with category', async () => {
    render(
      <MemoryRouter
        future={{
          v7_startTransition: true,
          v7_relativeSplatPath: true,
        }}
      >
        <Articles />
      </MemoryRouter>,
    );

    await userEvent.click(screen.getByRole('button', { name: /Мастер/ }));

    expect(screen.queryByRole('heading', { name: 'Чайник не включается' })).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();
    expect(screen.getByText('Автор:')).toBeInTheDocument();

    // Click "Все авторы" to reset author filter (since category was never set)
    await userEvent.click(screen.getByRole('button', { name: /Все авторы/ }));
    // Wait for filter panel to close
    const toggle = screen.getByRole('button', { name: /^Фильтры/ });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');

    expect(
      await screen.findByRole('heading', { name: 'Чайник не включается' }),
    ).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();
  });

  it('filters by author when an article has no author metadata', async () => {
    render(
      <MemoryRouter
        future={{
          v7_startTransition: true,
          v7_relativeSplatPath: true,
        }}
      >
        <Articles />
      </MemoryRouter>,
    );

    expect(screen.getByRole('heading', { name: 'Статья без автора' })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: /Мастер/ }));

    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Статья без автора' })).not.toBeInTheDocument();
  });

  it('filters articles by category and resets the filter', async () => {
    render(
      <MemoryRouter
        future={{
          v7_startTransition: true,
          v7_relativeSplatPath: true,
        }}
      >
        <Articles />
      </MemoryRouter>,
    );

    expect(screen.getByRole('heading', { name: 'Чайник не включается' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: /Ремонт смартфонов/ }));

    expect(screen.queryByRole('heading', { name: 'Чайник не включается' })).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();
    expect(screen.getByText('Категория:')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Сбросить' }));

    expect(screen.getByRole('heading', { name: 'Чайник не включается' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Смартфон не заряжается' })).toBeInTheDocument();
  });
});

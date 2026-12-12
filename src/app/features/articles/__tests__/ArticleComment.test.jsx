import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import ArticleComment from '../ArticleComment';

jest.mock('app/state/language', () => ({
  useLanguage: () => (s => s)
}));

const comment = {
  id: 10,
  articleId: 1,
  parentId: null,
  author: { id: 1, name: 'Автор', avatar: '', role: 1 },
  text: '',
  createdAt: new Date('2026-11-04T10:00:00Z'),
  updatedAt: null,
  deleted: true,
  isEditable: false,
  isDeletable: false,
  children: [],
};

describe('ArticleComment', () => {
  it('allows replying to a soft-deleted comment', async () => {
    const onReply = jest.fn().mockResolvedValue(undefined);

    render(
      <ArticleComment
        comment={comment}
        currentUserId={1}
        onReply={onReply}
        onEdit={jest.fn()}
        onDelete={jest.fn()}
      />,
    );

    expect(screen.getByText('This comment has been deleted.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Ответить' }));

    expect(screen.getByPlaceholderText(/Ответ на комментарий/)).toBeInTheDocument();
  });
});

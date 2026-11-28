import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import {
  addBlogPost,
  type BlogAuthor,
  deleteBlogPost,
  editBlogPost,
  getBlogPosts,
  getBlogTopicById,
  getBlogTopics,
} from '../state/api/blog';
import { useUser } from '../state/user';

const ARTICLE_QUERY_KEYS = {
  all: ['articles'] as const,
  list: () => [...ARTICLE_QUERY_KEYS.all, 'list'] as const,
  detail: (id: number) => [...ARTICLE_QUERY_KEYS.all, 'detail', id] as const,
  comments: (articleId: number, userId: number) =>
    [...ARTICLE_QUERY_KEYS.all, 'comments', articleId, userId] as const,
  commentsRoot: (articleId: number) => [...ARTICLE_QUERY_KEYS.all, 'comments', articleId] as const,
} as const;

function toArticleAuthor(user: ReturnType<typeof useUser>['user']): BlogAuthor | undefined {
  if (!user.id) return undefined;

  return {
    id: user.id,
    name: user.fullname || user.name || 'Пользователь',
    avatar: user.avatar || '',
    role: Number(user.role) || 1,
  };
}

function useInvalidateArticle(articleId: number) {
  const queryClient = useQueryClient();

  return () => {
    queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.commentsRoot(articleId) });
    queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.detail(articleId) });
    queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.list() });
  };
}

export function useArticles() {
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.list(),
    queryFn: getBlogTopics,
    staleTime: 60_000,
  });
}

export function useArticle(id: number) {
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.detail(id),
    queryFn: () => getBlogTopicById(id),
    enabled: Number.isInteger(id) && id > 0,
    staleTime: 60_000,
  });
}

export function useArticleComments(articleId: number, userId = 0) {
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.comments(articleId, userId),
    queryFn: () => getBlogPosts(articleId, userId),
    enabled: Number.isInteger(articleId) && articleId > 0,
  });
}

export function useAddArticleComment(articleId: number) {
  const invalidate = useInvalidateArticle(articleId);
  const { user } = useUser();

  return useMutation({
    mutationFn: (params: { articleId: number; parentId?: number | null; text: string }) =>
      addBlogPost({ ...params, author: toArticleAuthor(user) }),
    onSuccess: invalidate,
  });
}

export function useEditArticleComment(articleId: number) {
  const invalidate = useInvalidateArticle(articleId);
  const { user } = useUser();

  return useMutation({
    mutationFn: (params: { id: number; text: string }) =>
      editBlogPost({ ...params, viewerId: user.id || 0 }),
    onSuccess: invalidate,
  });
}

export function useDeleteArticleComment(articleId: number) {
  const invalidate = useInvalidateArticle(articleId);
  const { user } = useUser();

  return useMutation({
    mutationFn: (id: number) => deleteBlogPost(id, user.id || 0),
    onSuccess: invalidate,
  });
}

export { ARTICLE_QUERY_KEYS };
export type { BlogAuthor };
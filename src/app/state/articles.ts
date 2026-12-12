/**
 * Консолидированный модуль состояния для статей и комментариев:
 * парсинг, нормализация данных, React Query хуки.
 */
import { QueryClient, useMutation, useQuery } from '@tanstack/react-query';

import CONFIG from 'config';
import { useUser, UserRole } from './user';
import { authorizedUserId } from './auth';
import { API_BASE_URL } from './api/request';
import * as api from './api/article';
import { cutString, countUnicodeChars } from 'app/shared/lib/string';

export type { ArticleBlock, ArticleAuthor } from './api/article';

const EXCERPT_TEXT_LIMIT = 240;

function resolveMediaURL(file?: string): string {
  if (!file) return '';
  if (/^(?:https?:)?\/\//i.test(file)) return file;
  if (/^(?:data|blob):/i.test(file)) return /^data:image\//i.test(file) ? file : '';
  const dropboxMatch = file.match(/^dropbox:(\d+)$/i);
  if (dropboxMatch) return `${API_BASE_URL}dropbox/file/${dropboxMatch[1]}`;
  if (/^[a-z][a-z\d+.-]*:/i.test(file)) return '';
  return file;
}

export type Article = {
  id: number;
  topicId: number;
  topic: string;
  title: string;
  author: api.ArticleAuthor;
  createdAt: Date;
  publishedAt: Date | null;
  updatedAt: Date | null;
  commentsCount: number;
  formatVersion: string;
  excerpt: string;
  blocks: api.ArticleBlock[];
  charLength: number;
  coverUrl: string;
};

/** Комментарий к статье. */
export type ArticleComment = {
  id: number;
  articleId: number;
  parentId: number | null;
  author: api.ArticleAuthor;
  text: string;
  createdAt: Date;
  updatedAt: Date | null;
  deleted: boolean;
  isEditable: boolean;
  isDeletable: boolean;
};

function buildPlainText(blocks: api.ArticleBlock[]) {
  if (!Array.isArray(blocks)) return '';

  return blocks
    .map(block => {
      const parts: string[] = [];

      if (typeof block.text === 'string') parts.push(block.text);
      if (typeof block.title === 'string') parts.push(block.title);
      if (typeof block.caption === 'string') parts.push(block.caption);
      if (typeof block.alt === 'string') parts.push(block.alt);

      if (Array.isArray(block.items)) {
        for (const item of block.items) {
          if (typeof item === 'string') parts.push(item);
          else if (item && typeof item === 'object') {
            const entry = item as Record<string, unknown>;
            if (typeof entry.title === 'string') parts.push(entry.title);
            if (typeof entry.text === 'string') parts.push(entry.text);
            if (typeof entry.caption === 'string') parts.push(entry.caption);
          }
        }
      }

      if (Array.isArray(block.headers)) {
        parts.push(...block.headers.filter((header): header is string => typeof header === 'string'));
      }

      if (Array.isArray(block.rows)) {
        for (const row of block.rows) {
          if (Array.isArray(row)) {
            parts.push(...row.filter((cell): cell is string => typeof cell === 'string'));
          }
        }
      }

      return parts.join(' ');
    })
    .join(' ').replace(/\s\s+/g, ' ').trim();
}

function buildExcerpt(text: string) {
  const trimmed = text.replace(/\s+/g, ' ').trim();
  const result = cutString(trimmed, EXCERPT_TEXT_LIMIT);
  if (result.length === trimmed.length) return trimmed;
  return `${result.trimEnd()}…`;
}

/** Нормализует контент статьи, вычисляя обложки и выдержки. */
function normalizeArticle(article: api.Article) {
  const blocks = Array.isArray(article.blocks)
    ? article.blocks
      .filter(block => block?.type)
      .map(block => {
        const ret = { ...block };
        if (block.file) ret.file = resolveMediaURL(String(block.file || ''));
        if (block.images && Array.isArray(block.images)) {
          if ('object' === typeof block.images[0]) {
            ret.images = block.images.map(image =>
              'object' === typeof image ?
                {
                  ...image,
                  file: resolveMediaURL(String(image.file || ''))
                } :
              'string' === typeof image ?
                resolveMediaURL(String(image || '')) :
                image
            );
          }
        }
        if (block.items && Array.isArray(block.items)) {
          ret.items = block.items.map(item =>
            'object' === typeof item
            ? {
                ...item,
                ...(item.image ? { image: resolveMediaURL(String(item.image || ''))} : null)
              }
            : item
          );
        }
        return ret;
      })
    : [];

  const plainText = buildPlainText(blocks);

  const author = {
    id: Number.isInteger(article.author?.id) && article.author.id > 0 ? article.author.id : 0,
    name: String(article.author?.name || ''),
    avatar: String(article.author?.avatar || ''),
    role: Object.values(UserRole).includes(article.author.role) ? article.author.role : 0,
  };

  return {
    id: Number.isInteger(article.id) && article.id > 0 ? article.id : 0,
    topicId: Number.isInteger(article.topic_id) && article.topic_id > 0 ? article.topic_id : 0,
    topic: String(article.topic_name ?? ''),
    title: String(article.title ?? ''),
    author,
    createdAt: new Date(Date.parse(article.created_at) || 0),
    publishedAt: article.published_at && Date.parse(article.published_at) ? new Date(article.published_at) : null,
    updatedAt: article.updated_at && Date.parse(article.updated_at) ? new Date(article.updated_at) : null,
    commentsCount: Number.isInteger(article.comments_count) && article.comments_count > 0 ? article.comments_count : 0,
    excerpt: String(article.excerpt || '').trim() || buildExcerpt(plainText),
    coverUrl: resolveMediaURL(String(article.cover?.file || '')),
    formatVersion: String(article.format_version || ''),
    charLength: countUnicodeChars(plainText),
    blocks
  } as Article;
}

/** Получить список нормализованных статей. */
async function getArticles() {
  const articles = await api.getArticles();
  return articles.map(normalizeArticle);
}

/** Получить нормализованную статью по ID. */
async function getArticleById(id: number) {
  const article = await api.getArticleById(id);
  return normalizeArticle(article);
}

/** Нормализует комментарии к статье, проверяя данные, поступившие от API. */
function normalizeArticleComment(comment: api.ArticleComment, userId: number) {
  const author = {
    id: Number.isInteger(comment.author?.id) && comment.author.id > 0 ? comment.author.id : 0,
    name: String(comment.author?.name || ''),
    avatar: String(comment.author?.avatar || ''),
    role: Object.values(UserRole).includes(comment.author.role) ? comment.author.role : 0,
  };
  
  const deleted = !!comment.deleted && comment.deleted !== '0';

  return {
    id: Number(comment.id ?? 0),
    articleId: Number(comment.article_id ?? 0),
    parentId: Number.isInteger(comment.parent_id) ? comment.parent_id : null,
    author,
    text: String(comment.text || ''),
    createdAt: new Date(Date.parse(comment.created_at) || 0),
    updatedAt: comment.updated_at && Date.parse(comment.updated_at) ? new Date(comment.updated_at) : null,
    deleted,
    isEditable: !!comment.is_last && comment.is_last !== '0' && !deleted && userId > 0 && author.id === userId,
    isDeletable: !!comment.is_last && comment.is_last !== '0' && !deleted && userId > 0 && author.id === userId,
  } as ArticleComment;
}

/** Получить список нормализованных комментариев к статье. */
async function getArticleComments(articleId: number, userId: number) {
  const comments = await api.getArticleComments(articleId);
  return comments.map(comment => normalizeArticleComment(comment, userId));
}

const ARTICLE_QUERY_KEYS = {
  all: ['articles'] as const,
  list: () => [...ARTICLE_QUERY_KEYS.all, 'list'] as const,
  detail: (id: number) => [...ARTICLE_QUERY_KEYS.all, 'detail', id] as const,
  comments: (articleId: number, userId: number) =>
    [...ARTICLE_QUERY_KEYS.all, 'comments', articleId, userId] as const,
  commentsRoot: (articleId: number) => [...ARTICLE_QUERY_KEYS.all, 'comments', articleId] as const,
} as const;

function invalidateArticle(queryClient: QueryClient, articleId: number) {
  queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.commentsRoot(articleId) });
  queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.detail(articleId) });
  queryClient.invalidateQueries({ queryKey: ARTICLE_QUERY_KEYS.list() });
}

export function useArticles() {
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.list(),
    queryFn: getArticles,
    staleTime: CONFIG.API.articlesStaleTime ?? 60_000,
  });
}

export function useArticle(id: number) {
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.detail(id),
    queryFn: () => getArticleById(id),
    enabled: Number.isInteger(id) && id > 0,
    staleTime: CONFIG.API.articlesStaleTime ?? 60_000,
  });
}

export function useArticleComments(articleId: number) {
  const { user } = useUser();
  return useQuery({
    queryKey: ARTICLE_QUERY_KEYS.comments(articleId, user.id ?? 0),
    queryFn: () => getArticleComments(articleId, user.id ?? 0),
    enabled: Number.isInteger(articleId) && articleId > 0,
  });
}

export function useAddArticleComment() {
  const { user } = useUser();
  return useMutation({
    mutationFn: async (params: { articleId: number; parentId: number | null; text: string }, { client }) => {
      if (!user.id) throw new Error('User must be authorized.');
      if (!params.articleId) throw new Error('Article ID not specified.');
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');
      const result = await api.addArticleComment(params);
      invalidateArticle(client, params.articleId);
      return Number.isInteger(result.id) ? result.id : undefined;
    }
  });
}

export function useEditArticleComment(articleId: number) {
  const { user } = useUser();
  return useMutation({
    mutationFn: async (params: { id: number; text: string }, {client}) => {
      if (!Number.isInteger(articleId) || articleId <= 0) throw new Error('Invalid article ID.');
      if (!user.id) throw new Error('User must be authorized.');
      if (!params.id) throw new Error('Comment ID not specified.');
      if (!params.text) throw new Error('Comment text not specified.');
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');

      const comments = await client.ensureQueryData({
        queryKey: ARTICLE_QUERY_KEYS.comments(articleId, user.id),
        queryFn: () => getArticleComments(articleId, user.id),
      });
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');
      const comment = comments.find(comment => comment.id === params.id);
      if (!comment) throw new Error('Comment not found.');
      if (!comment.isEditable) throw new Error('Comment not editable.');

      const result = await api.editArticleComment(params);
      invalidateArticle(client, articleId);
      return result.ok === true;
    }
  });
}

export function useDeleteArticleComment(articleId: number) {
  const { user } = useUser();
  return useMutation({
    mutationFn: async (id: number, {client}) => {
      if (!Number.isInteger(articleId) || articleId <= 0) throw new Error('Invalid article ID.');
      if (!user.id) throw new Error('User must be authorized.');
      if (!id) throw new Error('Comment ID not specified.');
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');

      const comments = await client.ensureQueryData({
        queryKey: ARTICLE_QUERY_KEYS.comments(articleId, user.id),
        queryFn: () => getArticleComments(articleId, user.id),
      });
      if (user.id !== authorizedUserId()) throw new Error('User has changed.');
      const comment = comments.find(comment => comment.id === id);
      if (!comment) throw new Error('Comment not found.');
      if (!comment.isDeletable) throw new Error('Comment not deletable.');

      const result = await api.deleteArticleComment(id);
      invalidateArticle(client, articleId);
      return result.ok === true;
    }
  });
}

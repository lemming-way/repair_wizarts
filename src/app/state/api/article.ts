/**
 * Модуль api для статей и комментариев.
 * Чистые вызовы API для статей и комментариев, а также типы данных.
 */
import { post } from './request';

/** Блок статьи */
export type ArticleBlock = {
  type: string;
  [key: string]: unknown;
};

/** Иллюстрация статьи */
export type ArticleCover = {
  file: string;
  alt: string;
};

/** Автор статьи или комментария. */
export type ArticleAuthor = {
  id: number;
  name: string;
  avatar: string;
  role: number;
};

/** Статья блога без основного текста (сырые данные от API). */
export type ArticleMeta = {
  id: number;
  topic_id: number;
  topic_name: string;
  title: string;
  excerpt?: string | null;
  cover?: ArticleCover | null;
  author: ArticleAuthor;
  created_at: string;
  published_at?: string | null;
  updated_at?: string | null;
  comments_count: number;
};

/** Статья блога (сырые данные от API). */
export type Article = ArticleMeta & {
  format_version?: string;
  blocks?: ArticleBlock[];
};

/** Комментарий к статье. */
export type ArticleComment = {
  id: number;
  article_id: number;
  parent_id: number | null;
  author: ArticleAuthor;
  text: string;
  created_at: string;
  updated_at: string | null;
  deleted: 0 | 1 | '0' | '1';
  is_last: 0 | 1 | '0' | '1';
};

const API_PATH = 'script/template/repair_api';

function buildPayload(data: Record<string, unknown>) {
  return {
    is_var: 1,
    s_t_data: data,
  };
}

/** Получить список топиков/статей блога. */
export function getArticles() {
  const payload = buildPayload({ action: 'getArticles' });
  return post<Article[]>(API_PATH, payload);
}

/** Получить статью блога по её идентификатору. */
export function getArticleById(id: number) {
  const payload = buildPayload({ action: 'getArticleById', id });
  return post<Article>(API_PATH, payload);
}

/** Получить посты/комментарии к статье. */
export function getArticleComments(articleId: number) {
  const payload = buildPayload({
    action: 'getArticleComments',
    articleId,
  });
  return post<ArticleComment[]>(API_PATH, payload);
}

/** Добавить комментарий к статье. */
export function addArticleComment(params: {
  articleId: number;
  parentId: number | null;
  text: string;
}) {
  const payload = buildPayload({
    action: 'addArticleComment',
    articleId: params.articleId,
    parentId: params.parentId,
    text: params.text,
  });
  return post<{ id: number }>(API_PATH, payload);
}

/** Редактировать комментарий. */
export function editArticleComment(params: {
  id: number;
  text: string;
}) {
  const payload = buildPayload({
    action: 'editArticleComment',
    id: params.id,
    text: params.text,
  });
  return post<{ ok: boolean }>(API_PATH, payload);
}

/** Удалить комментарий. */
export async function deleteArticleComment(id: number) {
  const payload = buildPayload({
    action: 'deleteArticleComment',
    id,
  });
  return post<{ ok: boolean }>(API_PATH, payload);
}

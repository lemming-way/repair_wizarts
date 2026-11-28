import { Link } from 'react-router-dom';

import { getInitials, resolveMediaUrl } from 'app/shared/lib/blog';
import { formatDate } from 'app/shared/lib/formatDate';
import { CalendarIcon, CommentIcon } from 'app/shared/ui/BlogIcons';
import { AnyImage } from 'app/shared/ui/AnyMedia';
import styles from './Article.module.css';

function ArticleCard({ article }) {
  return (
    <Link className={styles.articleCardLink} to={`/articles/${article.id}`}>
      <article className={styles.articleCard}>
        {article.cover_url ? (
          /^dropbox:\d+$/i.test(article.cover_url) ? (
            <AnyImage
              className={styles.articleCardImage}
              src={Number(article.cover_url.match(/^dropbox:(\d+)$/i)?.[1])}
              alt=""
              loading="lazy"
            />
          ) : (
            <img
              className={styles.articleCardImage}
              src={resolveMediaUrl(article.cover_url)}
              alt=""
              loading="lazy"
            />
          )
        ) : (
          <div className={styles.articleCardImagePlaceholder} aria-hidden="true">
            {getInitials(article.topic_name)}
          </div>
        )}
        <div className={styles.articleCardBody}>
          <span className={styles.articleCardTopic}>{article.topic_name}</span>
          <h2 className={styles.articleCardTitle}>{article.title}</h2>
          {article.excerpt && <p className={styles.articleCardExcerpt}>{article.excerpt}</p>}
          <div className={styles.articleCardMeta}>
            <span>
              <CalendarIcon />
              {formatDate(article.published_at || article.created_at)}
            </span>
            <span>
              <CommentIcon />
              {article.comments_count}
            </span>
          </div>
        </div>
      </article>
    </Link>
  );
}

export default ArticleCard;
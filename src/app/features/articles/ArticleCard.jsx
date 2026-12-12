import { Link } from 'react-router-dom';

import { getInitials } from 'app/shared/lib/string';
import { formatDate } from 'app/shared/lib/formatDate';
import { CalendarIcon, CommentIcon } from './ArticleIcons';
import styles from './Article.module.css';

function ArticleCard({ article }) {
  return (
    <Link className={styles.articleCardLink} to={`/articles/${article.id}`}>
      <article className={styles.articleCard}>
        {article.coverUrl ? (
          <img
            className={styles.articleCardImage}
            src={article.coverUrl}
            alt=""
            loading="lazy"
          />
        ) : (
          <div className={styles.articleCardImagePlaceholder} aria-hidden="true">
            {getInitials(article.topic)}
          </div>
        )}
        <div className={styles.articleCardBody}>
          <span className={styles.articleCardTopic}>{article.topic}</span>
          <h2 className={styles.articleCardTitle}>{article.title}</h2>
          {article.excerpt && <p className={styles.articleCardExcerpt}>{article.excerpt}</p>}
          <div className={styles.articleCardMeta}>
            <span>
              <CalendarIcon />
              {formatDate(article.publishedAt || article.createdAt)}
            </span>
            <span>
              <CommentIcon />
              {article.commentsCount}
            </span>
          </div>
        </div>
      </article>
    </Link>
  );
}

export default ArticleCard;

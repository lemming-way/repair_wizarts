import { useState } from 'react';

import { getInitials } from 'app/shared/lib/string';
import styles from './Article.module.css';

function ArticleAvatar({ name, src, size = 'md' }) {
  const [failed, setFailed] = useState(false);
  const className = size === 'lg' ? styles.avatarLg : styles.avatar;

  if (!src || failed) {
    return <span className={`${styles.avatarFallback} ${className}`}>{getInitials(name)}</span>;
  }

  return (
    <img
      className={className}
      src={src}
      alt={name}
      loading="lazy"
      onError={() => setFailed(true)}
    />
  );
}

export default ArticleAvatar;

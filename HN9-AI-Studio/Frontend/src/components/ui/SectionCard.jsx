export default function SectionCard({
  title,
  description,
  actions,
  footer,
  children,
  className = '',
  flush = false,
  as: Tag = 'section',
  ...rest
}) {
  const classes = ['section-card', flush ? 'section-card--flush' : '', className].filter(Boolean).join(' ');

  return (
    <Tag className={classes} {...rest}>
      {(title || description || actions) ? (
        <div className="section-card__head">
          <div>
            {title ? <h2 className="section-card__title">{title}</h2> : null}
            {description ? <p className="section-card__description">{description}</p> : null}
          </div>
          {actions ? <div className="section-card__actions">{actions}</div> : null}
        </div>
      ) : null}
      <div className="section-card__body">{children}</div>
      {footer ? <div className="section-card__foot">{footer}</div> : null}
    </Tag>
  );
}

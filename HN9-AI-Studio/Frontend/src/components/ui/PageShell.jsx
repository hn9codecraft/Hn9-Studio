export default function PageShell({ title, description, meta, actions, children }) {
  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <h1 className="page-header__title">{title}</h1>
          {description ? <p className="page-header__description">{description}</p> : null}
          {meta ? <p className="page-header__meta">{meta}</p> : null}
        </div>
        {actions ? <div className="page-header__aside">{actions}</div> : null}
      </header>
      {children}
    </div>
  );
}

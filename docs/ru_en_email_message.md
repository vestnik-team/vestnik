# Шаблоны писем напоминаний и уведомлений (RU / EN)

## Переменные шаблонов (OJS)

| Переменная | Значение |
|---|---|
| `{$recipientName}` | Имя (или имя и отчество) получателя |
| `{$reviewerName}` | ФИО рецензента (для уведомления члену редколлегии) |
| `{$submissionTitle}` | Название рукописи |
| `{$responseDueDate}` | Срок ответа на приглашение |
| `{$acceptUrl}` | Ссылка для согласия в одно нажатие («Да») |
| `{$declineUrl}` | Ссылка для отказа в одно нажатие («Нет») |
| `{$submissionUrl}` | Ссылка на карточку статьи в OJS (для члена редколлегии) |
| `{$contextName}` | Название журнала |

---

## 1. Первое напоминание рецензенту (7 дней)

### RU

**Тема:** Напоминание о приглашении к рецензированию: «{$submissionTitle}»

Здравствуйте, {$recipientName}!

Направляем напоминание о нашем приглашении выступить рецензентом рукописи «{$submissionTitle}» для журнала «{$contextName}».

Будем очень признательны, если Вы сможете сообщить о своём решении до {$responseDueDate}.

Ответить можно в одно нажатие:
- Согласиться на рецензирование: {$acceptUrl}
- Отклонить приглашение: {$declineUrl}

Если сейчас нет возможности взяться за рецензию, мы с полным пониманием отнесёмся к отказу - это поможет нам быстрее передать статью другому специалисту.

С уважением,
Редакция журнала «{$contextName}»

### EN

**Subject:** Reminder: Review invitation for "{$submissionTitle}"

Dear {$recipientName},

This is a reminder regarding our invitation to review the manuscript "{$submissionTitle}" for {$contextName}.

We would be very grateful if you could let us know your decision by {$responseDueDate}.

You can respond with a single click:
- Accept invitation: {$acceptUrl}
- Decline invitation: {$declineUrl}

If you are unavailable at this time, please feel free to decline — this will help us promptly invite another reviewer.

Kind regards,
Editorial Office, {$contextName}

---

## 2. Второе напоминание рецензенту (14 дней)

### RU

**Тема:** Повторное напоминание о рецензировании: «{$submissionTitle}»

Здравствуйте, {$recipientName}!

Повторно обращаемся к Вам по поводу приглашения к рецензированию рукописи «{$submissionTitle}» для журнала «{$contextName}».

Будем очень благодарны за Ваш ответ до {$responseDueDate}. Вы можете принять или отклонить приглашение в одно нажатие:
- Согласиться на рецензирование: {$acceptUrl}
- Отклонить приглашение: {$declineUrl}

Если к указанной дате ответ не поступит, мы предположим, что Вы сейчас заняты, и автоматически снимем приглашение, чтобы больше Вас не беспокоить.

С уважением,
Редакция журнала «{$contextName}»

### EN

**Subject:** Follow-up reminder: Review invitation for "{$submissionTitle}"

Dear {$recipientName},

We are following up regarding our invitation to review the manuscript "{$submissionTitle}" for {$contextName}.

We would greatly appreciate your response by {$responseDueDate}. You can accept or decline the invitation with a single click:
- Accept invitation: {$acceptUrl}
- Decline invitation: {$declineUrl}

If we do not hear from you by this date, we will assume that you are currently unavailable and automatically withdraw the invitation so as not to trouble you further.

Kind regards,
Editorial Office, {$contextName}

---

## 3. Письмо рецензенту о снятии приглашения (21 день)

### RU

**Тема:** Приглашение к рецензированию снято: «{$submissionTitle}»

Здравствуйте, {$recipientName}!

Поскольку до {$responseDueDate} ответ на наше приглашение к рецензированию рукописи «{$submissionTitle}» не поступил, мы предположили, что сейчас у Вас нет возможности взяться за работу и сняли приглашение.

Никаких действий с Вашей стороны больше не требуется. Благодарим за уделённое внимание и будем рады сотрудничеству в будущих выпусках журнала «{$contextName}»!

С уважением,
Редакция журнала «{$contextName}»

### EN

**Subject:** Review invitation withdrawn: "{$submissionTitle}"

Dear {$recipientName},

Since we did not receive a response by {$responseDueDate} regarding our invitation to review the manuscript "{$submissionTitle}", we assumed you are currently unavailable and have withdrawn the invitation.

No further action is required on your part. Thank you for your time, and we hope to collaborate with you on future submissions to {$contextName}.

Kind regards,
Editorial Office, {$contextName}

---

## 4. Уведомление члену редколлегии о снятии приглашения (21 день)

### RU

**Тема:** Требуется новый рецензент: «{$submissionTitle}»

Здравствуйте, {$recipientName}!

Приглашение рецензенту {$reviewerName} по статье «{$submissionTitle}» снято автоматически (истёк срок ответа — 21 день, до {$responseDueDate}).

Пожалуйста, назначьте другого рецензента в карточке статьи:
{$submissionUrl}

С уважением,
Система уведомлений «{$contextName}»

### EN

**Subject:** New reviewer needed: "{$submissionTitle}"

Dear {$recipientName},

The review invitation sent to {$reviewerName} for the manuscript "{$submissionTitle}" has been automatically withdrawn after 21 days with no response (deadline: {$responseDueDate}).

Please assign another reviewer via the submission page:
{$submissionUrl}

Kind regards,
{$contextName} Notification System
* [Introduction](#s1)
  * [What is a project :paperclip: ?](#s1-1)
  * [What are balances :balance_scale: ?](#s1-2)
  * [What is a member :ok_woman: ?](#s1-3)
  * [What is a bill :dollar: ?](#s1-4)
* [Create a project](#s2)
  * [Shared access](#s2-1)
    * [Share link permissions](#s2-1-1)
* [Create a member](#s3)
* [Create a bill](#s4)
* [Project statistics](#s5)
* [Settle the project](#s6)
* [Use a member as a shared bank account or cash pot :bank: ?](#s7)

# <a id='s1' />Introduction

Things you should know:

* "Sometimes small tools save big time" (:blond_haired_person: MacGyver)
* Most (all?) fields are mandatory in Cospend. The cold interface messages will tell you that.

## <a id='s1-1' />What is a project :paperclip: ?

A project contains members and bills. A project is a way to manage what is spent in a group of persons.
It's a way to know who paid what for whom and when and who owes how much to the group.
Debts are not personal, a member who has a debt in the group (negative balance) can pay anyone in the group
to bring his/her balance back to zero and leave the group. This will have an effect on other's balances.

## <a id='s1-2' />What are balances :balance_scale: ?

The balance value represents the situation of a member in a project.
A positive balance indicates that the member payed more for the group than the grouped payed for them.
By keeping an eye on the balance, one can stop taking care of exactly how much they owe to each project member.

If member A has a negative balance, -10 for example, it just means A owes 10$ to the group.
Any payment of 10$ to the group (or a sub part of the group) will bring the balance back to zero.
It does not matter who it was payed for.

All those actions have the same effect on the member A's balance => Make it raise of 10:

0. Member A pays 20$ for a cake that is eaten by A and B (one bill payed by A with A and B as owers)
1. Member A pays 10$ to member B (one bill payed by A with B as ower)
2. Member A pays 5$ to member B and 5$ to member C (one bill payed by A with B as ower, another bill payed by A with C as ower)
3. Member A pays a 15$ cake eaten by A, B and C (on bill payed by A with A, B and C as owers)

The only difference is the effect on other members balances:

0. -10 in B's balance
1. -10 in B's balance
2. -5 in B's balance and -5 in C's balance
3. -5 in each ower's balance

## <a id='s1-3' />What is a member :ok_woman: ?

A member has a name, a weight and can be activated or not. When a member is disabled, it cannot be part of a new bill (as a payer or an ower). A disabled member will appear in member list until their balance reaches 0.

A member can be one real person. This is the most common case. Just add one member for each person in the group you want to manage.

A member can also be a sub-group of persons. For example, if Alice and Bob are a couple and want to be considered as one member in MoneyBuster, it is possible. Just create a member named "Alice & Bob" with a weight of 2. This way, when they are concerned by a bill payed by someone else, the member "Alice & Bob" will owe 2 shares of this bill, not one.

For example if Roger, with a weight of 1, pays a 30 euros bill which concerns Robert and "Alice & Bob", the balance of Roger is going up of 30. The bill concerns Roger (weight = 1) and "Alice & Bob" (weight = 2). The sum of the members weight is 3, this means we have to split the bill in 3 shares. Roger will owe 1 share (10 euros) and "Alice & Bob" will owe 2 shares (20 euros).

A member can also have a weight of 0. It then consumes no share of the bills it is concerned by: it never owes anything, but it is still credited the whole amount when it is the payer. This is handy to represent a money holder which is not a real group member, for example a shared bank account which pays the group's bills but should never be refunded, or a member who collects money from outside the group (gifts, street shows, etc.). To credit such a member, set it as the bill payer and include it among the owers. See [Use a member as a shared bank account or cash pot](#s7) for a detailed example.

If all the owers of a bill have a weight of 0, the bill is split evenly between them, as if they all had a weight of 1.

It seems simple enough to do it intuitively with a small example but it gets really complicated for a bigger one. Let the tool do the job. :eyeglasses:

## <a id='s1-4' />What is a bill :dollar: ?

A bill is a spending from one member which concerns one or more members in the project. A bill is defined by a name, an amount, a payer, a date and a list of owers.

# <a id='s2' />Create a project

When you first visit the app, there is no project yet.

A project is defined by an ID and a name.

Cospend and SplitWise CSV project files can be imported in Cospend.

## <a id='s2-0' />CSV project file format

A Cospend project CSV file contains several sections, each starting with a header line: members, bills, categories, payment modes and currencies.

* Members section: `id,name,weight,active,color`. The `id` column is optional and only valid inside the file.
* Bills section: `what,amount,date,timestamp,payer_name,payer_weight,payer_active,owers,owerids,repeat,repeatfreq,repeatallactive,repeatuntil,categoryid,paymentmode,paymentmodeid,comment,deleted`. Only `what`, `amount`, one of `date`/`timestamp`, `payer_name`, `payer_weight` and `owers` are required.

Bill owers can be listed either as comma-separated member names in the `owers` column, or, when the members section provides `id` values, as comma-separated member ids in the optional `owerids` column. Using `owerids` is the only way to export and import back a member whose name contains a comma. When `owerids` is set on a bill row, it takes precedence over `owers` and all referenced members must be declared in the members section. Files without the `id` and `owerids` columns (including IHateMoney files) keep working as before.

Member ids in the file are only used to link bills to members: on import, members are always recreated with fresh ids.

## <a id='s2-1' />Shared access

Cospend lets you share your projects with users, groups and circles.
It is also possible to create public share links to share a project with people who don't have an account on your Nextcloud instance.
Public share links can be password protected.

## <a id='s2-1-1' />Share link permissions

There are 4 permission levels for shared links: 

* Viewer: read-only access
* Participant: can create, modify or delete bills
* Maintainer: same as participant + can create, modify, disable or delete a project member + can create, modify and delete categories, payment modes and currencies
* Admin: same as maintainer + can rename and delete project + can toggle bill deletion and auto-export + can modify categories or payment modes order

# <a id='s3' />Create a member

This is pretty simple. Press "+" in the project drop-down menu and then press "add a member".

Just provide a user name and that's it. Member is added with a weight of 1 and is activated by default.

# <a id='s4' />Create a bill

Pretty simple too. Press the "new bill" button. Fill all fields and press the "Save bill" button.

# <a id='s4-1' />Filter the bill list

The bill list can be filtered with the search field and the "Filters" button on top of the list.
You can filter by category, by payment mode and by member.
The member filter shows the bills the selected member paid or is among the owers of.
Filters also apply to the trash bin view.

# <a id='s5' />Project statistics

The filters on top of the statistics page apply to all the statistics charts and tables.

# <a id='s6' />Settle the project

This feature gives you an optimal project settlement/reimbursement plan to put everyone's balance back to 0.

# <a id='s7' />Use a member as a shared bank account or cash pot :bank: ?

Some groups don't pay bills from personal pockets. The money sits in a shared place: a joint bank account, a cash box, an envelope. Bills are paid from there, and members top it up from time to time.

You can represent this shared place with a member having a weight of 0 and keep tracking who owes what to the group.

## The pot member's balance

Create a member named "Bank" (or "Cash pot") with a weight of 0.

Its balance has a special meaning: **the bank member's balance is the opposite of what is actually in the pot.**

* bank balance = -100 => the pot contains 100
* bank balance = 0 => the pot is empty

This is because a balance is what a member owes to the group, and the pot always holds the group's money.

## Putting money in the pot

When a member puts money in the pot (deposit, refill), create a bill with this member as payer and the bank as the only ower:

* bill "Alice's deposit": payer = Alice, amount = 100, ower = Bank

Alice's balance goes up (she paid in) and the bank's balance goes down: the pot now holds her money.

## Paying a bill from the pot

When the pot pays for the group, create a normal bill with the bank as payer and the real members as owers. Ticking the bank in the owers is harmless, it will owe nothing (weight 0):

* bill "Rent": payer = Bank, amount = 100, owers = Alice, Bob

Each ower owes their share of the rent to the pot, and the bank's balance goes back up: the pot shrank by 100.

## A full example

| bill | payer | amount | owers | Bank balance | Alice | Bob | actually in the pot |
|---|---|---|---|---|---|---|---|
| (start) | | | | 0 | 0 | 0 | 0 |
| Alice's deposit | Alice | 100 | Bank | -100 | +100 | 0 | 100 |
| Bob's deposit | Bob | 100 | Bank | -200 | +100 | +100 | 200 |
| Rent | Bank | 100 | Alice, Bob | -100 | +50 | +50 | 100 |

How to read it: the pot contains 100, which is the opposite of the bank's -100 balance. Alice put 100 in and consumed 50 of rent, so she still has 50 of credit in the pot. Bob is in the same situation. A negative balance for a real member would mean they consumed more than they put in and must top the pot up.

Settlement suggestions involving the bank member are not reimbursements between people: "Bank pays Alice 50" simply means Alice can withdraw 50 from the pot, and "Alice pays Bank 50" means Alice should put 50 in.

## What not to do

Do not create a bill "paid by the bank, for everybody" to say that the pot contains 200. This makes the bank a creditor: the members would owe 200 they already put in, and the bank's balance would no longer reflect the pot contents.

Only use bills paid by the bank for money that actually leaves the pot to pay for the group.

## Money coming from outside

Sometimes money appears in the pot without a member putting it in: a gift, show income, collective subsidies. Such a windfall belongs to the group, so record it as if each member had deposited their share: one bill per member, payer = the member, ower = the bank, amount = their share. The bank's balance keeps matching the pot contents, and each member temporarily carries their share as credit, which the bills paid by the pot will consume.

If you prefer not to split the windfall between members, simply don't record it and only record the bills it pays for, refilling the pot with regular deposits afterwards. The bank's balance then only tracks the recorded flows.
